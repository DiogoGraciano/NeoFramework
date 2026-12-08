<?php

declare(strict_types=1);

namespace NeoFramework\Core\Http;

use NeoFramework\Core\Routing\RouteDefinition;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Static bridge for legacy static helpers; HttpKernel always clears it in finally. */
final class RequestScopeContext
{
    private static ?RequestScopeInterface $current = null;
    /** @var array<int,RequestScopeInterface> */
    private static array $coroutines = [];
    private static ?bool $swooleCoroutines = null;
    /** @var (\Closure(): int)|null */
    private static ?\Closure $cidResolver = null;

    // Slots para materialização lazy de RequestScope em workers sequenciais:
    // evita alocar `new RequestScope()` em rotas stateless que nunca consultam o escopo.
    private static ?ServerRequestInterface $lazyRequest = null;
    private static ?RouteDefinition $lazyRoute = null;
    private static ?EventDispatcherInterface $lazyDispatcher = null;
    private static ?string $lazyRequestId = null;

    /**
     * Permite que runtimes sequenciais (ex.: Swoole com `enable_coroutine => false`
     * e Workerman) desabilitem o lookup de coroutine ID no hot path.
     *
     * @internal
     */
    public static function setCoroutineAware(bool $enabled): void
    {
        self::$swooleCoroutines = $enabled ? null : false;
    }

    /** @internal */
    public static function isCoroutineAware(): bool
    {
        if (self::$swooleCoroutines === null) {
            self::coroutineId();
        }

        return self::$swooleCoroutines === true;
    }

    /**
     * Retorna o ID da corrotina Swoole corrente, ou null fora de corrotina.
     *
     * @internal
     */
    public static function currentCoroutineId(): ?int
    {
        if (self::$swooleCoroutines === false) {
            return null;
        }

        return self::coroutineId();
    }

    /**
     * Registra um escopo lazy para workers sequenciais (sem alocar `RequestScope`).
     * Só é materializado se algum código chamar `current()` ou ler `RequestAttributes::SCOPE`.
     *
     * @internal
     */
    public static function enterLazy(
        ServerRequestInterface $request,
        RouteDefinition $route,
        EventDispatcherInterface $dispatcher,
        ?string $requestId,
    ): void {
        self::$current = null;
        self::$lazyRequest = $request;
        self::$lazyRoute = $route;
        self::$lazyDispatcher = $dispatcher;
        self::$lazyRequestId = $requestId;
    }

    /**
     * Encerra o escopo lazy e devolve o `RequestScope` caso tenha sido materializado.
     *
     * @internal
     */
    public static function leaveLazy(): ?RequestScopeInterface
    {
        self::$lazyRequest = null;
        self::$lazyRoute = null;
        self::$lazyDispatcher = null;
        self::$lazyRequestId = null;

        if (self::$current !== null) {
            $scope = self::$current;
            self::$current = null;

            return $scope;
        }

        return null;
    }

    public static function enter(RequestScopeInterface $scope): void
    {
        self::$lazyRequest = null;
        self::$lazyRoute = null;
        self::$lazyDispatcher = null;
        self::$lazyRequestId = null;

        if (self::$swooleCoroutines === false) {
            self::$current = $scope;

            return;
        }

        $coroutine = self::coroutineId();
        if ($coroutine !== null) {
            self::$coroutines[$coroutine] = $scope;

            return;
        }

        self::$current = $scope;
    }

    public static function current(): ?RequestScopeInterface
    {
        if (self::$swooleCoroutines === false) {
            if (self::$current !== null) {
                return self::$current;
            }
            if (self::$lazyRequest !== null && self::$lazyDispatcher !== null) {
                return self::materializeLazy();
            }

            return null;
        }

        $coroutine = self::coroutineId();
        if ($coroutine !== null) {
            return self::$coroutines[$coroutine] ?? null;
        }

        if (self::$current !== null) {
            return self::$current;
        }
        if (self::$lazyRequest !== null && self::$lazyDispatcher !== null) {
            return self::materializeLazy();
        }

        return null;
    }

    public static function leave(RequestScopeInterface $scope): void
    {
        if (self::$swooleCoroutines === false) {
            if (self::$current === $scope) {
                self::$current = null;
            }

            return;
        }

        $coroutine = self::coroutineId();
        if ($coroutine !== null) {
            if ((self::$coroutines[$coroutine] ?? null) === $scope) unset(self::$coroutines[$coroutine]);

            return;
        }

        if (self::$current === $scope) self::$current = null;
    }

    private static function materializeLazy(): RequestScope
    {
        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = self::$lazyDispatcher;
        $scope = RequestScope::forKernel($dispatcher, false, self::$lazyRequestId, self::$lazyRequestId === null);
        $scope->request = self::$lazyRequest;
        $scope->route = self::$lazyRoute;
        $scope->routeVariables = [];

        self::$lazyRequest = null;
        self::$lazyRoute = null;
        self::$lazyDispatcher = null;
        self::$lazyRequestId = null;

        return self::$current = $scope;
    }

    /** Swoole não é dependência do Core; a consulta dinâmica mantém-o opcional. */
    private static function coroutineId(): ?int
    {
        if (self::$swooleCoroutines === null) {
            self::$swooleCoroutines = extension_loaded('swoole') && class_exists('Swoole\\Coroutine', false);
            if (self::$swooleCoroutines) {
                /** @var callable(): int $callable */
                $callable = ['Swoole\\Coroutine', 'getCid'];
                self::$cidResolver = \Closure::fromCallable($callable);
            }
        }

        if (!self::$swooleCoroutines || self::$cidResolver === null) {
            return null;
        }

        $id = (self::$cidResolver)();

        return is_int($id) && $id >= 0 ? $id : null;
    }
}
