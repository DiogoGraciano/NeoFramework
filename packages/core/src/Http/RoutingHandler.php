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
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class RoutingHandler implements RequestHandlerInterface
{
    public function __construct(private Matcher $matcher, private ContainerInterface $container, private MiddlewareResolver $resolver) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $host = $request->getUri()->getHost();
        $this->assertTrustedHost($host);

        $path = BasePath::strip($request->getUri()->getPath(), (string) $request->getAttribute(RequestAttributes::BASE_PATH, ''));
        $match = $this->matcher->match($request->getMethod(), $path, $host);
        if ($match->status === 'not_found') throw new NotFoundException();
        if ($match->status === 'options') return (new \NeoFramework\Core\Response(204))->withHeader('Allow', implode(', ', $match->allowedMethods));
        if ($match->status === 'method_not_allowed') throw new MethodNotAllowedException($match->allowedMethods);
        $request = $request->withAttribute(RequestAttributes::ROUTE, $match->route)->withAttribute(RequestAttributes::ROUTE_VARIABLES, $match->variables);
        $scope = $request->getAttribute(RequestAttributes::SCOPE);
        if ($scope instanceof RequestScopeInterface) { $scope->set(ServerRequestInterface::class, $request); $scope->set(RequestAttributes::ROUTE, $match->route); $scope->set(RequestAttributes::ROUTE_VARIABLES, $match->variables); }
        Events::dispatch(new RouteMatched($request, $match->route, $match->variables));

        // Autentica passivamente antes do RateLimitMiddleware para que
        // RateLimitKey::User e UserOrIp conheçam a identidade autenticada.
        if ($match->route->rateLimit !== null && AuthContext::current()->identity === null) {
            $this->tryAuthenticate($match->route, $request);
        }

        $rateLimit = $match->route->rateLimit === null ? [] : [new RateLimitMiddleware($this->rateLimiter(), $this->rateLimitPolicies())];

        return (new Pipeline([...$match->route->middleware, ...$rateLimit, Csrf::class], $this->resolver, new ActionHandler($match->route, $match->variables, $this->container)))->handle($request);
    }

    private function assertTrustedHost(string $host): void
    {
        if ($host === '') return;

        $trusted = HttpConfig::from(Config::repository())->trustedHosts;
        if ($trusted === []) return;

        $normalized = strtolower($host);
        foreach ($trusted as $allowed) {
            if (strtolower($allowed) === $normalized) return;
        }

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
