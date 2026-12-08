<?php
declare(strict_types=1);

namespace NeoFramework\Core\Http;

use NeoFramework\Core\Attributes\Authenticated;
use NeoFramework\Core\Attributes\Authorize;
use NeoFramework\Core\Auth\AuthContext;
use NeoFramework\Core\Auth\BearerTokenGuard;
use NeoFramework\Core\Auth\GuardRegistry;
use NeoFramework\Core\Auth\InMemoryTokenRepository;
use NeoFramework\Core\Auth\NullUserProvider;
use NeoFramework\Core\Auth\SessionGuard;
use NeoFramework\Core\Config;
use NeoFramework\Core\Config\ConfigRepositoryInterface;
use NeoFramework\Core\Config\HttpConfig;
use NeoFramework\Core\Events\Events;
use NeoFramework\Core\Events\RouteMatched;
use NeoFramework\Core\Exceptions\BadRequestException;
use NeoFramework\Core\Exceptions\MethodNotAllowedException;
use NeoFramework\Core\Exceptions\NotFoundException;
use NeoFramework\Core\Middleware\Csrf;
use NeoFramework\Core\Middleware\RateLimitMiddleware;
use NeoFramework\Core\RateLimit\FixedWindowRateLimiter;
use NeoFramework\Core\RateLimit\InMemoryRateLimitStore;
use NeoFramework\Core\RateLimit\RateLimiterInterface;
use NeoFramework\Core\RateLimit\RateLimitPolicyRegistry;
use NeoFramework\Core\Routing\Matcher;
use NeoFramework\Core\Routing\RouteDefinition;
use NeoFramework\Core\Runtime\FastServerRequestInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class RoutingHandler implements RequestHandlerInterface
{
    private const SAFE_METHODS = ['GET' => true, 'HEAD' => true, 'OPTIONS' => true, 'TRACE' => true];

    private ?ConfigRepositoryInterface $cachedConfigRepo = null;
    /** @var list<string> */
    private array $cachedTrustedHosts = [];

    public function __construct(
        private readonly Matcher $matcher,
        private readonly ContainerInterface $container,
        private readonly MiddlewareResolver $resolver,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $isLazyRuntime = $request instanceof FastServerRequestInterface;
        if ($isLazyRuntime) {
            $host = $request->rawHost();
            $rawPath = $request->rawPath();
        } else {
            $uri = $request->getUri();
            $host = $uri->getHost();
            $rawPath = $uri->getPath();
        }
        $this->assertTrustedHost($host);

        $basePath = (string) $request->getAttribute(RequestAttributes::BASE_PATH, '');
        $path = $basePath === '' ? $rawPath : BasePath::strip($rawPath, $basePath);
        $method = $request->getMethod();
        $match = $this->matcher->match($method, $path, $host);
        if ($match->status === 'not_found') throw new NotFoundException();
        if ($match->status === 'options') return (new \NeoFramework\Core\Response(204))->withHeader('Allow', implode(', ', $match->allowedMethods));
        if ($match->status === 'method_not_allowed') throw new MethodNotAllowedException($match->allowedMethods);
        $request = $isLazyRuntime
            ? $request->attachRouteAttributes(
                RequestAttributes::ROUTE,
                $match->route,
                RequestAttributes::ROUTE_VARIABLES,
                $match->variables,
            )
            : $request->withAttribute(RequestAttributes::ROUTE, $match->route)
                ->withAttribute(RequestAttributes::ROUTE_VARIABLES, $match->variables);
        $scope = $request->getAttribute(RequestAttributes::SCOPE);
        if ($scope instanceof RequestScope) {
            $scope->request = $request;
            $scope->route = $match->route;
            $scope->routeVariables = $match->variables;
            $hasListeners = $scope->hasListeners;
        } elseif ($scope instanceof RequestScopeInterface) {
            $scope->set(ServerRequestInterface::class, $request);
            $scope->set(RequestAttributes::ROUTE, $match->route);
            $scope->set(RequestAttributes::ROUTE_VARIABLES, $match->variables);
            $hasListeners = Events::hasListeners();
        } else {
            $hasListeners = Events::hasListeners();
        }
        if ($hasListeners) {
            Events::dispatch(new RouteMatched($request, $match->route, $match->variables));
        }

        // Autentica passivamente antes do RateLimitMiddleware para que
        // RateLimitKey::User e UserOrIp conheçam a identidade autenticada.
        if ($match->route->rateLimit !== null && AuthContext::current()->identity === null) {
            $this->tryAuthenticate($match->route, $request);
        }

        $needsCsrf = $match->route->csrf && !isset(self::SAFE_METHODS[$method]) && !isset(self::SAFE_METHODS[strtoupper($method)]);
        if ($match->route->middleware === [] && $match->route->rateLimit === null && !$needsCsrf) {
            return ActionHandler::invoke($match->route, $match->variables, $request, $this->container, $hasListeners);
        }

        $middleware = $match->route->middleware;
        if ($match->route->rateLimit !== null) {
            $middleware[] = new RateLimitMiddleware($this->rateLimiter(), $this->rateLimitPolicies());
        }
        if ($needsCsrf) {
            $middleware[] = Csrf::class;
        }

        return (new Pipeline($middleware, $this->resolver, new ActionHandler($match->route, $match->variables, $this->container)))->handle($request);
    }

    private function assertTrustedHost(string $host): void
    {
        if ($host === '') return;

        $repo = Config::repository();
        if ($this->cachedConfigRepo !== $repo) {
            $this->cachedTrustedHosts = array_map('strtolower', HttpConfig::from($repo)->trustedHosts);
            $this->cachedConfigRepo = $repo;
        }

        if ($this->cachedTrustedHosts === []) return;

        $normalized = strtolower($host);
        if (in_array($normalized, $this->cachedTrustedHosts, true)) return;

        throw new BadRequestException('Untrusted Host header.');
    }

    private function tryAuthenticate(RouteDefinition $route, ServerRequestInterface $request): void
    {
        if (!method_exists($route->controller, $route->action)) return;

        $method = new \ReflectionMethod($route->controller, $route->action);
        $authAttributes = $method->getAttributes(Authenticated::class) ?: $method->getDeclaringClass()->getAttributes(Authenticated::class);
        $hasAuthorize = $method->getAttributes(Authorize::class) !== [] || $method->getDeclaringClass()->getAttributes(Authorize::class) !== [];
        if ($authAttributes === [] && !$hasAuthorize) return;

        $guard = $authAttributes !== [] ? $authAttributes[0]->newInstance()->guard : 'session';
        $this->guards()->authenticate($request, $guard);
    }

    private function guards(): GuardRegistry
    {
        if ($this->hasExplicitEntry(GuardRegistry::class)) {
            $registry = $this->container->get(GuardRegistry::class);
            if ($registry instanceof GuardRegistry) return $registry;
        }

        $users = new NullUserProvider();

        return new GuardRegistry(new SessionGuard($users), new BearerTokenGuard(new InMemoryTokenRepository(), $users));
    }

    private function hasExplicitEntry(string $id): bool
    {
        if ($this->container instanceof \NeoFramework\Core\Container) {
            return $this->container->hasExplicitDefinition($id);
        }
        if ($this->container instanceof \DI\Container) {
            return in_array($id, $this->container->getKnownEntryNames(), true);
        }

        return $this->container->has($id);
    }

    private function rateLimiter(): RateLimiterInterface
    {
        if ($this->container->has(RateLimiterInterface::class)) {
            $limiter = $this->container->get(RateLimiterInterface::class);
            if ($limiter instanceof RateLimiterInterface) return $limiter;
        }

        return new FixedWindowRateLimiter(new InMemoryRateLimitStore());
    }

    private function rateLimitPolicies(): RateLimitPolicyRegistry
    {
        if ($this->container->has(RateLimitPolicyRegistry::class)) {
            $policies = $this->container->get(RateLimitPolicyRegistry::class);
            if ($policies instanceof RateLimitPolicyRegistry) return $policies;
        }

        return new RateLimitPolicyRegistry();
    }
}
