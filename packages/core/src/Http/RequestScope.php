<?php

declare(strict_types=1);

namespace NeoFramework\Core\Http;

use NeoFramework\Core\Events\Events;
use NeoFramework\Core\HttpKernel;
use NeoFramework\Core\Routing\RouteDefinition;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;

final class RequestScope implements RequestScopeInterface, ResettableInterface
{
    public ?ServerRequestInterface $request = null;
    public ?RouteDefinition $route = null;
    /** @var array<string,string>|null */
    public ?array $routeVariables = null;
    public ?EventDispatcherInterface $dispatcher = null;
    public bool $hasListeners = false;

    private ?string $requestId = null;
    private bool $lazyRequestId = false;
    private bool $hasCustomLogContext = false;

    /** @var array<string,mixed> */
    private array $values = [];

    /**
     * @param array<string,mixed> $values
     */
    public function __construct(array $values = [])
    {
        if ($values !== []) {
            foreach ($values as $id => $value) {
                $this->set($id, $value);
            }
        }
    }

    /**
     * Inicializa os slots quentes sem alocar arrays intermediários nem closures.
     *
     * @internal
     */
    public static function forKernel(
        EventDispatcherInterface $dispatcher,
        bool $hasListeners,
        ?string $requestId = null,
        bool $lazyRequestId = false,
    ): self {
        $scope = new self();
        $scope->dispatcher = $dispatcher;
        $scope->hasListeners = $hasListeners;
        $scope->requestId = $requestId;
        $scope->lazyRequestId = $lazyRequestId;

        return $scope;
    }

    public function set(string $id, mixed $value): void
    {
        if ($id === ServerRequestInterface::class) {
            if ($value instanceof ServerRequestInterface) {
                $this->request = $value;
                unset($this->values[$id]);

                return;
            }
            $this->request = null;
        } elseif ($id === RequestAttributes::ROUTE) {
            if ($value instanceof RouteDefinition) {
                $this->route = $value;
                unset($this->values[$id]);

                return;
            }
            $this->route = null;
        } elseif ($id === RequestAttributes::ROUTE_VARIABLES) {
            if (is_array($value)) {
                $this->routeVariables = $value;
                unset($this->values[$id]);

                return;
            }
            $this->routeVariables = null;
        } elseif ($id === Events::KEY) {
            if ($value instanceof EventDispatcherInterface) {
                $this->dispatcher = $value;
                unset($this->values[$id]);

                return;
            }
            $this->dispatcher = null;
        } elseif ($id === 'neoframework.request_id') {
            if (is_string($value)) {
                $this->requestId = $value;
                $this->lazyRequestId = false;
                unset($this->values[$id]);

                return;
            }
            $this->requestId = null;
            $this->lazyRequestId = false;
        } elseif ($id === 'neoframework.log_context') {
            $this->hasCustomLogContext = true;
        }

        $this->values[$id] = $value;
    }

    public function get(string $id, mixed $default = null): mixed
    {
        if ($id === ServerRequestInterface::class) {
            return $this->request ?? ($this->values[$id] ?? $default);
        }
        if ($id === RequestAttributes::ROUTE) {
            return $this->route ?? ($this->values[$id] ?? $default);
        }
        if ($id === RequestAttributes::ROUTE_VARIABLES) {
            return $this->routeVariables ?? ($this->values[$id] ?? $default);
        }
        if ($id === Events::KEY) {
            return $this->dispatcher ?? ($this->values[$id] ?? $default);
        }
        if ($id === 'neoframework.request_id') {
            $resolved = $this->resolveRequestId();

            return $resolved ?? ($this->values[$id] ?? $default);
        }
        if ($id === 'neoframework.log_context' && !$this->hasCustomLogContext) {
            $resolved = $this->resolveRequestId();

            return $resolved !== null ? ['requestId' => $resolved] : $default;
        }

        return $this->values[$id] ?? $default;
    }

    public function has(string $id): bool
    {
        if ($id === ServerRequestInterface::class && $this->request !== null) {
            return true;
        }
        if ($id === RequestAttributes::ROUTE && $this->route !== null) {
            return true;
        }
        if ($id === RequestAttributes::ROUTE_VARIABLES && $this->routeVariables !== null) {
            return true;
        }
        if ($id === Events::KEY && $this->dispatcher !== null) {
            return true;
        }
        if ($id === 'neoframework.request_id' && ($this->requestId !== null || $this->lazyRequestId)) {
            return true;
        }
        if ($id === 'neoframework.log_context' && !$this->hasCustomLogContext && ($this->requestId !== null || $this->lazyRequestId)) {
            return true;
        }

        return array_key_exists($id, $this->values);
    }

    public function reset(): void
    {
        $this->request = null;
        $this->route = null;
        $this->routeVariables = null;
        $this->dispatcher = null;
        $this->hasListeners = false;
        $this->requestId = null;
        $this->lazyRequestId = false;
        $this->hasCustomLogContext = false;
        $this->values = [];
    }

    private function resolveRequestId(): ?string
    {
        if ($this->requestId === null && $this->lazyRequestId) {
            $this->lazyRequestId = false;
            $this->requestId = HttpKernel::resolveLazyRequestId($this->request);
        }

        return $this->requestId;
    }
}
