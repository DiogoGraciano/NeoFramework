<?php
declare(strict_types=1);

namespace NeoFramework\Core;

use NeoFramework\Core\Auth\AuthContext;
use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Core\Config\AppConfig;
use NeoFramework\Core\Config\ConfigRepositoryInterface;
use NeoFramework\Core\Config\CorsConfig;
use NeoFramework\Core\Config\HttpConfig;
use NeoFramework\Core\Config\SecurityHeadersConfig;
use NeoFramework\Core\Debug\DebugCollector;
use NeoFramework\Core\Events\RequestReceived;
use NeoFramework\Core\Events\ResponseCreated;
use NeoFramework\Core\Http\ActionHandler;
use NeoFramework\Core\Http\CompiledStaticRoute;
use NeoFramework\Core\Http\MiddlewareResolver;
use NeoFramework\Core\Http\MiddlewareStage;
use NeoFramework\Core\Http\RequestAttributes;
use NeoFramework\Core\Http\RequestScope;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\Http\ResponseNormalizer;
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
use NeoFramework\Core\Runtime\FastServerRequestInterface;
use NeoFramework\Core\Session\ScopedSessionState;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class HttpKernel
{
    private const SAFE_METHODS = ['GET' => true, 'HEAD' => true, 'OPTIONS' => true, 'TRACE' => true];

    private readonly MiddlewareResolver $resolver;
    private readonly RoutingHandler $routingHandler;
    private ?RequestHandlerInterface $entryHandler = null;
    private bool $pipelineInitialized = false;
    private bool $directRouting = false;
    private ?ErrorHandler $directErrorHandler = null;
    private readonly EventDispatcherInterface $baseDispatcher;
    private readonly bool $baseIsCoreDispatcher;
    private readonly bool $isCoreContainer;
    private readonly ?TracerInterface $baseTracer;
    private ?ConfigRepositoryInterface $cachedConfigRepo = null;
    private bool $cachedHasTrustedProxies = false;
    private bool $cachedHasTrustedHosts = false;
    private bool $cachedEmitRequestId = true;
    private bool $staticFastPathEligible = false;
    /** @var array<string,array<string,CompiledStaticRoute|false>> */
    private array $staticPlanCache = [];

    private static string $hexBuffer = '';
    private static int $hexOffset = 0;

    public function __construct(
        private readonly ContainerInterface $container,
        private readonly Matcher $matcher,
        private readonly array $middleware = [],
        private readonly bool $collectsDebugProfiles = false,
    ) {
        $this->resolver = new MiddlewareResolver($container);
        $this->routingHandler = new RoutingHandler($matcher, $container, $this->resolver);
        $this->baseDispatcher = \NeoFramework\Core\Events\DispatcherFactory::fromContainer($container);
        $this->baseIsCoreDispatcher = $this->baseDispatcher instanceof \NeoFramework\Core\Events\EventDispatcher;
        $this->isCoreContainer = $container instanceof Container;
        $tracer = $this->resolveTracer();
        $this->baseTracer = $tracer instanceof NullTracer ? null : $tracer;
    }

    /**
     * Descarta o buffer de entropia (deve ser chamado após fork em workers persistentes).
     */
    public static function resetEntropy(): void
    {
        self::$hexBuffer = '';
        self::$hexOffset = 0;
    }

    private function initPipeline(): void
    {
        $this->pipelineInitialized = true;
        $count = count($this->middleware);
        if ($count === 0) {
            $this->directRouting = true;
            $this->directErrorHandler = null;
            $this->entryHandler = $this->routingHandler;

            return;
        }

        if ($count === 1) {
            $resolved = $this->resolver->resolve($this->middleware[0]);
            if ($resolved instanceof ErrorHandler) {
                $this->directRouting = true;
                $this->directErrorHandler = $resolved;
                $this->entryHandler = new MiddlewareStage($resolved, $this->routingHandler);

                return;
            }
            $this->entryHandler = new MiddlewareStage($resolved, $this->routingHandler);

            return;
        }

        $handler = $this->routingHandler;
        for ($i = $count - 1; $i >= 0; $i--) {
            $handler = new MiddlewareStage($this->resolver->resolve($this->middleware[$i]), $handler);
        }

        $this->entryHandler = $handler;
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

    private function syncHttpConfig(): void
    {
        $repo = Config::repository();
        if ($this->cachedConfigRepo !== $repo) {
            $http = HttpConfig::from($repo);
            $this->cachedHasTrustedProxies = $http->trustedProxies !== [];
            $this->cachedHasTrustedHosts = $http->trustedHosts !== [];
            $this->cachedEmitRequestId = $http->requestId;
            $this->cachedConfigRepo = $repo;
            $this->staticFastPathEligible = $this->directRouting
                && !$this->collectsDebugProfiles
                && $this->baseTracer === null
                && !$this->cachedHasTrustedHosts
                && !$this->matcher->hasStaticHost()
                && $this->baseIsCoreDispatcher;
        }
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
        if ($this->cachedHasTrustedProxies && Url::isFromTrustedProxy()) {
            $forwarded = $request->getHeaderLine('X-Request-Id');
            if ($forwarded !== '' && preg_match('/^[A-Za-z0-9._-]{1,128}$/', $forwarded) === 1) {
                return $forwarded;
            }
        }

        return self::nextHexId();
    }

    /**
     * Resolve o ID de requisição sob demanda (quando `http.request_id` está desabilitado,
     * mas logs, error handlers ou middlewares consultam `neoframework.request_id`).
     *
     * @internal
     */
    public static function resolveLazyRequestId(?ServerRequestInterface $request): string
    {
        if ($request !== null && Url::isFromTrustedProxy()) {
            $forwarded = $request->getHeaderLine('X-Request-Id');
            if ($forwarded !== '' && preg_match('/^[A-Za-z0-9._-]{1,128}$/', $forwarded) === 1) {
                return $forwarded;
            }
        }

        return self::nextHexId();
    }

    private static function nextHexId(): string
    {
        if (self::$hexOffset + 32 > strlen(self::$hexBuffer)) {
            self::$hexBuffer = bin2hex(random_bytes(4096));
            self::$hexOffset = 0;
        }

        $id = substr(self::$hexBuffer, self::$hexOffset, 32);
        self::$hexOffset += 32;

        return $id;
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

        if (!$this->pipelineInitialized) {
            $this->initPipeline();
        }
        $this->syncHttpConfig();

        if (
            $this->staticFastPathEligible
            && $request instanceof FastServerRequestInterface
            && !$request->hasCustomAttributes()
            && $this->baseDispatcher instanceof \NeoFramework\Core\Events\EventDispatcher
            && $this->baseDispatcher->isEmpty()
            && session_status() !== PHP_SESSION_ACTIVE
        ) {
            $method = $request->getMethod();
            $path = $request->rawPath();
            $plan = $this->staticPlanCache[$method][$path] ?? null;
            if ($plan instanceof CompiledStaticRoute) {
                if ($this->isCoreContainer ? $plan->containerGeneration !== Container::generation() : $plan->diContainer !== $this->container) {
                    $this->staticPlanCache = [];
                    $plan = $this->resolveStaticPlan($method, $path);
                }
            } elseif ($plan === null) {
                $plan = $this->resolveStaticPlan($method, $path);
            } else {
                $plan = null;
            }

            if ($plan !== null) {
                $emitRequestId = $this->cachedEmitRequestId;
                $requestId = $emitRequestId ? $this->requestId($request) : null;
                $useLazyScope = !RequestScopeContext::isCoroutineAware();
                if ($useLazyScope) {
                    $request = $request->attachLazyKernelAndRoute($plan->route);
                    RequestScopeContext::enterLazy($request, $plan->route, $this->baseDispatcher, $requestId);
                    $scope = null;
                } else {
                    $scope = RequestScope::forKernel($this->baseDispatcher, false, $requestId, $requestId === null);
                    RequestScopeContext::enter($scope);
                    $request = $request->attachKernelAndRoute(
                        RequestAttributes::SCOPE,
                        $scope,
                        RequestAttributes::ROUTE,
                        $plan->route,
                        RequestAttributes::ROUTE_VARIABLES,
                        [],
                    );
                    $scope->request = $request;
                    $scope->route = $plan->route;
                    $scope->routeVariables = [];
                }

                $controller = $useLazyScope ? $plan->controller : clone $plan->controller;
                $defaultResponse = $controller->getResponse();
                $controller->setRequest($request);

                try {
                    try {
                        $result = $useLazyScope
                            ? ($plan->invoker)()
                            : $controller->{$plan->route->action}();
                        $response = $result instanceof ResponseInterface
                            ? $result
                            : ResponseNormalizer::normalize($result, $controller);
                    } catch (\Throwable $error) {
                        if ($this->directErrorHandler !== null) {
                            $response = $this->directErrorHandler->handleException($request, $error);
                        } else {
                            throw $error;
                        }
                    }

                    if ($emitRequestId && $requestId !== null) {
                        $response = $response instanceof Response
                            ? $response->withTrustedHeader('X-Request-Id', 'x-request-id', $requestId)
                            : $response->withHeader('X-Request-Id', $requestId);
                    }
                    if ($method !== 'GET' && strtoupper($method) === 'HEAD') {
                        $response = $response->withBody(new StringStream(''));
                    }

                    return $response;
                } finally {
                    if ($useLazyScope) {
                        $controller->setRequest($plan->emptyRequest);
                        if ($controller->getResponse() !== $defaultResponse || !$defaultResponse->isEmptyDefault()) {
                            $controller->setResponse(new Response());
                        }
                        $materialized = RequestScopeContext::leaveLazy();
                        if ($materialized !== null) {
                            if (session_status() === PHP_SESSION_ACTIVE && $materialized->has('neoframework.session')) {
                                $_SESSION = $materialized->get('neoframework.session', []);
                            }
                            $materialized->reset();
                        }
                    } elseif ($scope !== null) {
                        if (session_status() === PHP_SESSION_ACTIVE && $scope->has('neoframework.session')) {
                            $_SESSION = $scope->get('neoframework.session', []);
                        }
                        $scope->reset();
                        RequestScopeContext::leave($scope);
                    }
                }
            }
        }

        $dispatcher = $this->collectsDebugProfiles ? $this->dispatcher() : $this->baseDispatcher;
        $hasListeners = !($dispatcher instanceof \NeoFramework\Core\Events\EventDispatcher && $dispatcher->isEmpty());
        $emitRequestId = $this->cachedEmitRequestId;
        $needsEagerId = $emitRequestId || $hasListeners || $this->baseTracer !== null;

        if ($needsEagerId) {
            $requestId = $this->requestId($request);
            $scope = RequestScope::forKernel($dispatcher, $hasListeners, $requestId);
        } else {
            $requestId = null;
            $scope = RequestScope::forKernel($dispatcher, false, null, true);
        }

        $scopedSessionState = $request->getAttribute(RequestAttributes::SESSION_STATE);
        if ($scopedSessionState instanceof ScopedSessionState) {
            $scope->set(ScopedSessionState::SCOPE_KEY, $scopedSessionState);
        } elseif (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION)) {
            $scope->set('neoframework.session', $_SESSION);
        } else {
            $seededSession = $request->getAttribute(RequestAttributes::SESSION);
            if (is_array($seededSession)) {
                $scope->set('neoframework.session', $seededSession);
            }
        }

        RequestScopeContext::enter($scope);
        $keepUnshared = $this->directRouting && !$hasListeners && $this->baseTracer === null;
        $request = $request instanceof FastServerRequestInterface
            ? $request->attachInitialAttribute(RequestAttributes::SCOPE, $scope, $keepUnshared)
            : $request->withAttribute(RequestAttributes::SCOPE, $scope);
        $scope->request = $request;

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
                $dispatcher->dispatch(new RequestReceived($request, (string) $requestId));
            }
            if ($this->directRouting) {
                if ($this->directErrorHandler !== null) {
                    try {
                        $response = $this->routingHandler->handle($request);
                    } catch (\Throwable $error) {
                        $response = $this->directErrorHandler->handleException($request, $error);
                    }
                } else {
                    $response = $this->routingHandler->handle($request);
                }
            } else {
                $response = $this->entryHandler->handle($request);
            }
            // O ID acompanha a resposta quando habilitado (padrão true): permite
            // ligar o que o cliente viu ao que ficou registrado nos logs.
            if ($emitRequestId && $requestId !== null) {
                $response = $response instanceof Response
                    ? $response->withTrustedHeader('X-Request-Id', 'x-request-id', $requestId)
                    : $response->withHeader('X-Request-Id', $requestId);
            }
            $method = $request->getMethod();
            if ($method !== 'GET' && strtoupper($method) === 'HEAD') {
                $response = $response->withBody(new StringStream(''));
            }
            if ($span !== null) {
                $route = $scope->route;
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
            if ($scopedSessionState instanceof ScopedSessionState) {
                $scopedSessionState->commitFromScope($scope);
            } elseif (session_status() === PHP_SESSION_ACTIVE && $scope->has('neoframework.session')) {
                $session = $scope->get('neoframework.session', []);
                $_SESSION = $session;
            }
            $scope->reset();
            RequestScopeContext::leave($scope);
        }
    }

    private function resolveStaticPlan(string $method, string $path): ?CompiledStaticRoute
    {
        if (isset($this->staticPlanCache[$method][$path])) {
            $cached = $this->staticPlanCache[$method][$path];
            if ($cached === false) {
                return null;
            }
            $currentDi = $this->container instanceof Container ? $this->container->load() : $this->container;
            if ($cached->diContainer === $currentDi) {
                return $cached;
            }
            $this->staticPlanCache = [];
        }

        if (!$this->matcher->hasStaticEntry($method, $path)) {
            return null;
        }

        $match = $this->matcher->match($method, $path, null);
        if (
            $match->status !== 'found'
            || $match->route === null
            || $match->variables !== []
            || $match->route->middleware !== []
            || $match->route->rateLimit !== null
            || ($match->route->csrf && !isset(self::SAFE_METHODS[$method]) && !isset(self::SAFE_METHODS[strtoupper($method)]))
        ) {
            $this->staticPlanCache[$method][$path] = false;

            return null;
        }

        $plan = ActionHandler::tryCompileStaticPlan($match->route, $this->container);
        $this->staticPlanCache[$method][$path] = $plan ?? false;

        return $plan;
    }
}
