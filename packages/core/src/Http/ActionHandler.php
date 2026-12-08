<?php
declare(strict_types=1);

namespace NeoFramework\Core\Http;

use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Attributes\Authenticated;
use NeoFramework\Core\Attributes\Authorize;
use NeoFramework\Core\Attributes\CurrentUser;
use NeoFramework\Core\Auth\AuthContext;
use NeoFramework\Core\Auth\Authorizer;
use NeoFramework\Core\Auth\BearerTokenGuard;
use NeoFramework\Core\Auth\GuardRegistry;
use NeoFramework\Core\Auth\InMemoryTokenRepository;
use NeoFramework\Core\Auth\NullUserProvider;
use NeoFramework\Core\Auth\PolicyRegistry;
use NeoFramework\Core\Auth\SessionGuard;
use NeoFramework\Core\Events\ControllerInvoked;
use NeoFramework\Core\Events\ControllerInvoking;
use NeoFramework\Core\Events\Events;
use NeoFramework\Core\Exceptions\UnauthorizedException;
use NeoFramework\Core\Request;
use NeoFramework\Core\Response;
use NeoFramework\Core\Routing\RouteDefinition;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionMethod;

final class ActionHandler implements RequestHandlerInterface
{
    /**
     * @var array<string,array<string,array{
     *     method: ReflectionMethod,
     *     authentication: ?Authenticated,
     *     authorizations: list<Authorize>,
     *     hasOptionalCurrentUser: bool,
     *     hasAuth: bool,
     *     paramCount: int,
     *     paramNames: list<string>
     * }>>
     */
    private static array $metaCache = [];
    /** @var \WeakMap<\DI\Container,array<string,Controller>>|null */
    private static ?\WeakMap $controllerCache = null;
    private static ?\DI\Container $lastDiContainer = null;
    /** @var array<string,Controller> */
    private static array $lastControllerMap = [];
    private static ?Request $emptyRequest = null;

    public function __construct(
        private readonly RouteDefinition $route,
        private readonly array $variables,
        private readonly ContainerInterface $container,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return self::invoke($this->route, $this->variables, $request, $this->container);
    }

    /**
     * Tenta pré-compilar um plano de invocação direto para rotas estáticas sem
     * auth, sem parâmetros e com controller autowired (sem `DI\factory`).
     *
     * @internal
     */
    public static function tryCompileStaticPlan(RouteDefinition $route, ContainerInterface $container): ?CompiledStaticRoute
    {
        $diContainer = $container instanceof \NeoFramework\Core\Container
            ? $container->load()
            : ($container instanceof \DI\Container ? $container : null);
        if ($diContainer === null) {
            return null;
        }

        $cache = self::$controllerCache ??= new \WeakMap();
        $containerMap = $cache[$diContainer] ?? [];
        if (isset($containerMap[$route->controller])) {
            $controller = $containerMap[$route->controller];
        } else {
            if (in_array($route->controller, $diContainer->getKnownEntryNames(), true)) {
                return null;
            }
            $resolved = $diContainer->get($route->controller);
            if (!$resolved instanceof Controller) {
                return null;
            }
            $controller = $resolved;
            $containerMap[$route->controller] = $controller;
            $cache[$diContainer] = $containerMap;
            self::$lastDiContainer = $diContainer;
            self::$lastControllerMap = $containerMap;
        }

        $meta = self::$metaCache[$controller::class][$route->action] ?? self::metadata($controller::class, $route->action);
        if ($meta['hasAuth'] || $meta['paramCount'] !== 0) {
            return null;
        }

        /** @var callable(): mixed $callable */
        $callable = [$controller, $route->action];

        return new CompiledStaticRoute(
            $route,
            $controller,
            \Closure::fromCallable($callable),
            $diContainer,
            \NeoFramework\Core\Container::generation(),
            self::$emptyRequest ??= new Request(),
        );
    }

    /** @param array<string,string> $variables */
    public static function invoke(
        RouteDefinition $route,
        array $variables,
        ServerRequestInterface $request,
        ContainerInterface $container,
        ?bool $hasListeners = null,
    ): ResponseInterface {
        $diContainer = $container instanceof \NeoFramework\Core\Container
            ? $container->load()
            : ($container instanceof \DI\Container ? $container : null);

        if ($diContainer !== null) {
            if ($diContainer === self::$lastDiContainer && isset(self::$lastControllerMap[$route->controller])) {
                $controller = self::$lastControllerMap[$route->controller];
            } else {
                $cache = self::$controllerCache ??= new \WeakMap();
                $containerMap = $cache[$diContainer] ?? [];
                if (isset($containerMap[$route->controller])) {
                    $controller = $containerMap[$route->controller];
                } else {
                    // Checa ANTES de `get()`: o PHP-DI adiciona o entry a `resolvedEntries`
                    // após a primeira resolução, o que faria `getKnownEntryNames()` inclui-lo.
                    $isExplicit = in_array($route->controller, $diContainer->getKnownEntryNames(), true);
                    $resolved = $diContainer->get($route->controller);
                    if (!$resolved instanceof Controller) throw new \LogicException("{$route->controller} deve estender Controller.");
                    $controller = $resolved;
                    // Só cacheia controllers autowired (sem definição explícita no container),
                    // preservando fábricas customizadas (`DI\factory`) e invalidando automaticamente
                    // no `Container::reset()` porque o `WeakMap` é indexado pelo `DI\Container` real.
                    if (!$isExplicit) {
                        $containerMap[$route->controller] = $controller;
                        $cache[$diContainer] = $containerMap;
                    }
                }
                self::$lastDiContainer = $diContainer;
                self::$lastControllerMap = $containerMap;
            }
        } else {
            $resolved = $container->get($route->controller);
            if (!$resolved instanceof Controller) throw new \LogicException("{$route->controller} deve estender Controller.");
            $controller = $resolved;
        }

        $isolatedController = RequestScopeContext::isCoroutineAware();
        if ($isolatedController) {
            $controller = clone $controller;
        }

        $controller->setRequest($request);
        $defaultResponse = $controller->getResponse();

        try {
            $meta = self::$metaCache[$controller::class][$route->action] ?? self::metadata($controller::class, $route->action);
            if ($meta['hasAuth']) {
                $authentication = $meta['authentication'];
                $authorizations = $meta['authorizations'];
                $identity = AuthContext::current()->identity;
                if ($authentication !== null || $authorizations !== []) {
                    $guard = $authentication instanceof Authenticated ? $authentication->guard : 'session';
                    if ($identity === null) {
                        $identity = self::guards($container)->authenticate($request, $guard);
                    }
                    if ($identity === null) throw new UnauthorizedException();
                    if ($authentication !== null && array_diff($authentication->scopes, AuthContext::current()->scopes) !== []) {
                        throw new \NeoFramework\Core\Exceptions\ForbiddenException('Insufficient token scope');
                    }
                } elseif ($identity === null) {
                    self::guards($container)->authenticate($request, $request->getHeaderLine('Authorization') !== '' ? 'bearer' : 'session');
                }
            } else {
                $authorizations = [];
                $identity = null;
            }

            $arguments = $meta['paramCount'] === 0
                ? []
                : ArgumentResolver::resolve($meta['method'], $variables, $request, $container);

            if ($authorizations !== []) {
                $byName = [];
                foreach ($meta['paramNames'] as $index => $paramName) {
                    $byName[$paramName] = $arguments[$index];
                }
                $authorizer = self::authorizer($container);
                foreach ($authorizations as $rule) {
                    $subject = $rule->subject === null ? null : ($byName[$rule->subject] ?? $variables[$rule->subject] ?? null);
                    $authorizer->authorize($rule->ability, $identity, $subject);
                }
            }

            $hasListeners ??= Events::hasListeners();
            if ($hasListeners) {
                Events::dispatch(new ControllerInvoking($request, $route));
                $startedAt = hrtime(true);
            } else {
                $startedAt = 0;
            }

            $result = $meta['paramCount'] === 0
                ? $controller->{$route->action}()
                : $meta['method']->invokeArgs($controller, $arguments);

            // Só depois de retornar: se a action lançar, o evento do ciclo é
            // `ExceptionRaised`. Anunciar "invoked" com a duração de um trabalho
            // que não terminou poluiria qualquer média de latência.
            if ($hasListeners) {
                Events::dispatch(new ControllerInvoked($request, $route, (hrtime(true) - $startedAt) / 1_000_000));
            }

            return $result instanceof ResponseInterface ? $result : ResponseNormalizer::normalize($result, $controller);
        } finally {
            if (!$isolatedController) {
                $controller->setRequest(self::$emptyRequest ??= new Request());
                if ($controller->getResponse() !== $defaultResponse || !$defaultResponse->isEmptyDefault()) {
                    $controller->setResponse(new Response());
                }
            }
        }
    }

    /**
     * @return array{
     *     method: ReflectionMethod,
     *     authentication: ?Authenticated,
     *     authorizations: list<Authorize>,
     *     hasOptionalCurrentUser: bool,
     *     hasAuth: bool,
     *     paramCount: int,
     *     paramNames: list<string>
     * }
     */
    private static function metadata(string $class, string $action): array
    {
        if (isset(self::$metaCache[$class][$action])) {
            return self::$metaCache[$class][$action];
        }

        $method = new ReflectionMethod($class, $action);
        $declaringClass = $method->getDeclaringClass();

        $authAttrs = $method->getAttributes(Authenticated::class);
        if ($authAttrs === []) {
            $authAttrs = $declaringClass->getAttributes(Authenticated::class);
        }
        $authentication = $authAttrs === [] ? null : $authAttrs[0]->newInstance();

        $authorizations = [];
        foreach ([...$declaringClass->getAttributes(Authorize::class), ...$method->getAttributes(Authorize::class)] as $attr) {
            $authorizations[] = $attr->newInstance();
        }

        $hasOptionalCurrentUser = false;
        $paramNames = [];
        foreach ($method->getParameters() as $parameter) {
            $paramNames[] = $parameter->getName();
            if (!$hasOptionalCurrentUser && $parameter->getAttributes(CurrentUser::class) !== []) {
                $hasOptionalCurrentUser = true;
            }
        }

        return self::$metaCache[$class][$action] = [
            'method' => $method,
            'authentication' => $authentication,
            'authorizations' => $authorizations,
            'hasOptionalCurrentUser' => $hasOptionalCurrentUser,
            'hasAuth' => $authentication !== null || $authorizations !== [] || $hasOptionalCurrentUser,
            'paramCount' => count($paramNames),
            'paramNames' => $paramNames,
        ];
    }

    private static function guards(ContainerInterface $container): GuardRegistry
    {
        if (self::hasExplicitEntry($container, GuardRegistry::class)) {
            $registry = $container->get(GuardRegistry::class);
            if ($registry instanceof GuardRegistry) return $registry;
        }
        $users = new NullUserProvider();
        return new GuardRegistry(new SessionGuard($users), new BearerTokenGuard(new InMemoryTokenRepository(), $users));
    }

    private static function authorizer(ContainerInterface $container): Authorizer
    {
        if (self::hasExplicitEntry($container, Authorizer::class)) {
            $authorizer = $container->get(Authorizer::class);
            if ($authorizer instanceof Authorizer) return $authorizer;
        }
        return new Authorizer(new PolicyRegistry());
    }

    private static function hasExplicitEntry(ContainerInterface $container, string $id): bool
    {
        if ($container instanceof \NeoFramework\Core\Container) {
            return $container->hasExplicitDefinition($id);
        }
        if ($container instanceof \DI\Container) {
            return in_array($id, $container->getKnownEntryNames(), true);
        }

        return $container->has($id);
    }
}
