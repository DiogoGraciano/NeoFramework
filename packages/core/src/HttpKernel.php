<?php
declare(strict_types=1);

namespace NeoFramework\Core;

use NeoFramework\Core\Auth\AuthContext;
use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Core\Config\AppConfig;
use NeoFramework\Core\Config\ConfigRepositoryInterface;
use NeoFramework\Core\Config\CorsConfig;
use NeoFramework\Core\Config\SecurityHeadersConfig;
use NeoFramework\Core\Debug\DebugCollector;
use NeoFramework\Core\Events\Events;
use NeoFramework\Core\Events\RequestReceived;
use NeoFramework\Core\Events\ResponseCreated;
use NeoFramework\Core\Http\MiddlewareResolver;
use NeoFramework\Core\Http\MiddlewareStage;
use NeoFramework\Core\Http\RequestAttributes;
use NeoFramework\Core\Http\RequestScope;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\Http\RoutingHandler;
use NeoFramework\Core\Http\StringStream;
use NeoFramework\Core\Middleware\Cors;
use NeoFramework\Core\Middleware\DebugToolbarMiddleware;
use NeoFramework\Core\Middleware\ErrorHandler;
use NeoFramework\Core\Middleware\SecurityHeaders;
use NeoFramework\Core\Observability\NullTracer;
use NeoFramework\Core\Observability\TracerInterface;
use NeoFramework\Core\Routing\Matcher;
use NeoFramework\Core\Routing\RouteDefinition;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class HttpKernel
{
    private readonly MiddlewareResolver $resolver;
    private readonly RoutingHandler $routingHandler;
    private ?RequestHandlerInterface $entryHandler = null;
    private readonly EventDispatcherInterface $baseDispatcher;
    private readonly ?TracerInterface $baseTracer;

    private static string $entropyBuffer = '';
    private static int $entropyOffset = 0;
    private static int $entropyPid = 0;

    public function __construct(
        private readonly ContainerInterface $container,
        private readonly Matcher $matcher,
        private readonly array $middleware = [],
        private readonly bool $collectsDebugProfiles = false,
    ) {
        $this->resolver = new MiddlewareResolver($container);
        $this->routingHandler = new RoutingHandler($matcher, $container, $this->resolver);
        $this->baseDispatcher = \NeoFramework\Core\Events\DispatcherFactory::fromContainer($container);
        $tracer = $this->resolveTracer();
        $this->baseTracer = $tracer instanceof NullTracer ? null : $tracer;
    }

    private function entryHandler(): RequestHandlerInterface
    {
        if ($this->entryHandler !== null) {
            return $this->entryHandler;
        }

        $handler = $this->routingHandler;
        for ($i = count($this->middleware) - 1; $i >= 0; $i--) {
            $handler = new MiddlewareStage($this->resolver->resolve($this->middleware[$i]), $handler);
        }

        return $this->entryHandler = $handler;
    }
    public static function create(?ContainerInterface $container = null): self
    {
        $container ??= new Container();
        $config = $container->get(ConfigRepositoryInterface::class);
        $middleware = [];

        // Antes de tudo: a toolbar precisa medir o ciclo inteiro, inclusive o
        // tempo gasto nos outros middlewares. Só existe fora de produção — um
        // profiler exposto é um mapa da aplicação para quem o alcançar.
        $debug = AppConfig::from($config)->environment !== 'prod';
        if ($debug) $middleware[] = new DebugToolbarMiddleware(true);

        $securityHeaders = SecurityHeadersConfig::from($config);
        if ($securityHeaders->enabled) $middleware[] = new SecurityHeaders($securityHeaders->headers, $securityHeaders->viteCspRelax);
        $cors = CorsConfig::from($config);
        if ($cors->enabled) $middleware[] = new Cors($cors->middleware());
        $configured = \NeoFramework\Core\Support\ProjectRoot::path() . 'Config' . DIRECTORY_SEPARATOR . 'middleware.config.php';
        $middleware[] = ErrorHandler::class;
        if (is_file($configured)) $middleware = [...$middleware, ...(array) include $configured];
        return new self($container, new Matcher(RouteCache::get()), $middleware, $debug);
    }
    /**
     * ID da requisição.
     *
     * Aceita o `X-Request-Id` do proxy — é o que permite correlacionar o log da
     * aplicação com o do balanceador —, mas só quando o proxy é confiável, e
     * saneado: o valor vai para header de resposta e para log.
     */
    private function requestId(ServerRequestInterface $request): string
    {
        $forwarded = $request->getHeaderLine('X-Request-Id');

        if ($forwarded !== '' && Url::isFromTrustedProxy() && preg_match('/^[A-Za-z0-9._-]{1,128}$/', $forwarded) === 1) {
            return $forwarded;
        }

        $pid = getmypid() ?: 0;
        if (self::$entropyPid !== $pid || self::$entropyOffset + 16 > strlen(self::$entropyBuffer)) {
            self::$entropyBuffer = random_bytes(4096);
            self::$entropyOffset = 0;
            self::$entropyPid = $pid;
        }

        $bytes = substr(self::$entropyBuffer, self::$entropyOffset, 16);
        self::$entropyOffset += 16;

        return bin2hex($bytes);
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = $this->baseDispatcher;

        // O coletor é instanciado POR REQUISIÇÃO sobre um clone do provider:
        // mutar um ListenerProvider compartilhado no container acumularia
        // coletores a cada requisição num runtime persistente.
        if ($this->collectsDebugProfiles && $dispatcher instanceof \NeoFramework\Core\Events\EventDispatcher) {
            $provider = $dispatcher->provider();
            if ($provider instanceof \NeoFramework\Core\Events\ListenerProvider) {
                $scopedProvider = clone $provider;
                $collector = new DebugCollector();
                foreach ([
                    \NeoFramework\Core\Events\ControllerInvoked::class,
                    \NeoFramework\Core\Events\CacheAccessed::class,
                    \NeoFramework\Core\Events\QueryExecuted::class,
                    \NeoFramework\Core\Events\ResponseCreated::class,
                ] as $event) {
                    $scopedProvider->on($event, $collector);
                }

                return new \NeoFramework\Core\Events\EventDispatcher($scopedProvider);
            }
        }

        return $dispatcher;
    }

    private function resolveTracer(): TracerInterface
    {
        if ($this->container instanceof Container ? $this->container->hasExplicitDefinition(TracerInterface::class) : $this->container->has(TracerInterface::class)) {
            $tracer = $this->container->get(TracerInterface::class);
            if ($tracer instanceof TracerInterface) return $tracer;
        }

        return new NullTracer();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->collectsDebugProfiles && function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }

        $requestId = $this->requestId($request);
        $dispatcher = $this->dispatcher();
        $scopeValues = [
            'neoframework.request_id' => $requestId,
            'neoframework.log_context' => ['requestId' => $requestId],
            Events::KEY => $dispatcher,
        ];
        // A sessão PHP só é hidratada no escopo quando já está ativa ou foi
        // injetada (ex.: TestClient); fora disso o runtime abre sob demanda.
        $seededSession = $request->getAttribute(RequestAttributes::SESSION);
        if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION)) {
            $scopeValues['neoframework.session'] = $_SESSION;
        } elseif (is_array($seededSession)) {
            $scopeValues['neoframework.session'] = $seededSession;
        }

        $scope = new RequestScope($scopeValues);
        RequestScopeContext::enter($scope);
        $request = $request->withAttribute(RequestAttributes::SCOPE, $scope);
        $scope->set(ServerRequestInterface::class, $request);

        $hasListeners = !($dispatcher instanceof \NeoFramework\Core\Events\EventDispatcher && $dispatcher->isEmpty());
        $seededIdentity = $request->getAttribute(RequestAttributes::AUTH_IDENTITY);
        if ($seededIdentity instanceof IdentityInterface) {
            AuthContext::set($seededIdentity, (string) $request->getAttribute(RequestAttributes::AUTH_GUARD, 'session'));
        }
        $startedAt = $hasListeners ? microtime(true) : 0.0;
        $span = $this->baseTracer?->startSpan('http.request', [
            'http.request.method' => strtoupper($request->getMethod()),
            'url.path' => $request->getUri()->getPath(),
            'request.id' => $requestId,
        ]);

        try {
            if ($hasListeners) {
                $dispatcher->dispatch(new RequestReceived($request, $requestId));
            }
            $response = ($this->entryHandler ?? $this->entryHandler())->handle($request);
            // O ID acompanha a resposta: sem isso não há como ligar o que o
            // usuário viu ao que ficou no log.
            $response = $response instanceof Response
                ? $response->withTrustedHeader('X-Request-Id', 'x-request-id', $requestId)
                : $response->withHeader('X-Request-Id', $requestId);
            $method = $request->getMethod();
            if ($method !== 'GET' && strtoupper($method) === 'HEAD') {
                $response = $response->withBody(new StringStream(''));
            }
            if ($span !== null) {
                $route = $scope->get(RequestAttributes::ROUTE);
                if ($route instanceof RouteDefinition) {
                    $span->setAttribute('http.route', $route->path);
                }
                $span->setAttribute('http.response.status_code', $response->getStatusCode());
            }
            if ($hasListeners) {
                $dispatcher->dispatch(new ResponseCreated($request, $response, (microtime(true) - $startedAt) * 1000));
            }
            return $response;
        } catch (\Throwable $error) {
            $span?->recordException($error);
            throw $error;
        } finally {
            $span?->end();
            if (session_status() === PHP_SESSION_ACTIVE && $scope->has('neoframework.session')) {
                $session = $scope->get('neoframework.session', []);
                $_SESSION = $session;
            }
            $scope->reset();
            RequestScopeContext::leave($scope);
        }
    }
}
