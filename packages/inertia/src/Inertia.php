<?php
declare(strict_types=1);

namespace NeoFramework\Inertia;

use Closure;
use InvalidArgumentException;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\Http\RequestScopeInterface;
use NeoFramework\Core\Http\ResettableInterface;
use NeoFramework\Core\Response;
use NeoFramework\Core\Vite;
use NeoFramework\Inertia\Props\AlwaysProp;
use NeoFramework\Inertia\Props\DeferProp;
use NeoFramework\Inertia\Props\LazyProp;
use NeoFramework\Inertia\Props\MergeProp;
use NeoFramework\Inertia\Ssr\SsrGatewayInterface;
use NeoFramework\Inertia\Ssr\SsrResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use WeakMap;

/**
 * Gerenciador principal do Inertia.js para o NeoFramework.
 *
 * Isola props compartilhadas, override de versão e override de root view em
 * `RequestScopeContext::current()` durante requisições HTTP (seguro para
 * runtimes persistentes como FrankenPHP, RoadRunner, Swoole e Workerman) e
 * implementa `ResettableInterface`.
 */
final class Inertia implements ResettableInterface
{
    private const SCOPE_KEY = 'neoframework.inertia.state';

    private readonly string|Closure $defaultVersion;
    private readonly ?Closure $defaultRootView;
    private readonly ?Closure $headRenderer;

    /** @var array<string, mixed> */
    private array $fallbackShared = [];
    private string|Closure|null $fallbackVersion = null;
    private ?Closure $fallbackRootView = null;

    /**
     * @param (callable(): string)|string                                                         $defaultVersion
     * @param (callable(array<string, mixed>, string, string, array<string, mixed>): string)|null $defaultRootView
     * @param (callable(array<string, mixed>, ?SsrResponse): string)|null                         $headRenderer
     * @param list<string>                                                                        $viteEntrypoints
     */
    public function __construct(
        private readonly ?Vite $vite = null,
        private readonly ?SsrGatewayInterface $ssrGateway = null,
        string|callable $defaultVersion = '',
        ?callable $defaultRootView = null,
        ?callable $headRenderer = null,
        private readonly string $rootElementId = 'app',
        private readonly array $viteEntrypoints = [],
    ) {
        if ($this->rootElementId === '') {
            throw new InvalidArgumentException('Inertia root element id cannot be empty.');
        }

        $this->defaultVersion = is_string($defaultVersion)
            ? $defaultVersion
            : Closure::fromCallable($defaultVersion);
        $this->defaultRootView = $defaultRootView !== null ? Closure::fromCallable($defaultRootView) : null;
        $this->headRenderer = $headRenderer !== null ? Closure::fromCallable($headRenderer) : null;
    }

    public static function isInertiaRequest(ServerRequestInterface $request): bool
    {
        return strtolower($request->getHeaderLine('X-Inertia')) === 'true';
    }

    /**
     * @param string|array<string, mixed> $key
     */
    public function share(string|array $key, mixed $value = null): self
    {
        $state = $this->readState();

        if (is_array($key)) {
            $state['shared'] = array_merge($state['shared'], $key);
        } elseif (str_contains($key, '.')) {
            $this->setByDot($state['shared'], $key, $value);
        } else {
            $state['shared'][$key] = $value;
        }

        $this->writeState($state);

        return $this;
    }

    public function getShared(?string $key = null, mixed $default = null): mixed
    {
        $shared = $this->readState()['shared'];

        if ($key === null) {
            return $shared;
        }

        if (array_key_exists($key, $shared)) {
            return $shared[$key];
        }

        if (str_contains($key, '.')) {
            return $this->getByDot($shared, $key, $default);
        }

        return $default;
    }

    public function flushShared(): void
    {
        $state = $this->readState();
        $state['shared'] = [];
        $this->writeState($state);
    }

    /**
     * @param string|(callable(): string) $version
     */
    public function version(string|callable $version): self
    {
        $state = $this->readState();
        $state['version'] = is_string($version) ? $version : Closure::fromCallable($version);
        $this->writeState($state);

        return $this;
    }

    public function getVersion(): string
    {
        $version = $this->readState()['version'] ?? $this->defaultVersion;

        if ($version instanceof Closure) {
            return (string) $version();
        }

        return $version;
    }

    /**
     * @param callable(array<string, mixed>, string, string, array<string, mixed>): string $renderer
     */
    public function setRootView(callable $renderer): self
    {
        $state = $this->readState();
        $state['rootView'] = Closure::fromCallable($renderer);
        $this->writeState($state);

        return $this;
    }

    public function lazy(callable $callback): LazyProp
    {
        return new LazyProp($callback);
    }

    public function defer(callable $callback, string $group = 'default'): DeferProp
    {
        return new DeferProp($callback, $group);
    }

    public function always(mixed $value): AlwaysProp
    {
        return new AlwaysProp($value);
    }

    public function merge(mixed $value): MergeProp
    {
        return new MergeProp($value);
    }

    /**
     * @param array<string, mixed> $props
     */
    public function render(string $component, array $props = []): InertiaResponse
    {
        $state = $this->readState();
        $mergedProps = array_merge($state['shared'], $props);
        $rootView = $state['rootView'] ?? $this->defaultRootView;

        return new InertiaResponse(
            component: $component,
            props: $mergedProps,
            version: $this->getVersion(),
            rootView: $rootView,
            vite: $this->vite,
            headRenderer: $this->headRenderer,
            ssrGateway: $this->ssrGateway,
            rootElementId: $this->rootElementId,
            viteEntrypoints: $this->viteEntrypoints,
        );
    }

    public function location(string $url, ?ServerRequestInterface $request = null): ResponseInterface
    {
        if ($url === '') {
            throw new InvalidArgumentException('Location URL cannot be empty.');
        }

        if ($request === null) {
            $scopedRequest = RequestScopeContext::current()?->get(ServerRequestInterface::class);
            if ($scopedRequest instanceof ServerRequestInterface) {
                $request = $scopedRequest;
            }
        }

        if ($request !== null && self::isInertiaRequest($request)) {
            return (new Response(409))
                ->withHeader('X-Inertia-Location', $url)
                ->withHeader('Vary', 'X-Inertia');
        }

        return (new Response(302))
            ->withHeader('Location', $url);
    }

    public function reset(): void
    {
        $this->fallbackShared = [];
        $this->fallbackVersion = null;
        $this->fallbackRootView = null;

        $scope = RequestScopeContext::current();
        if ($scope !== null) {
            $map = $scope->get(self::SCOPE_KEY);
            if ($map instanceof WeakMap && isset($map[$this])) {
                unset($map[$this]);
            }
        }
    }

    /**
     * @internal usado pelo InertiaMiddleware para restaurar o estado da requisição em `finally`
     *
     * @return array{
     *     scope: ?RequestScopeInterface,
     *     hadScopeEntry: bool,
     *     state: array{shared: array<string, mixed>, version: string|Closure|null, rootView: ?Closure}
     * }
     */
    public function snapshot(): array
    {
        $scope = RequestScopeContext::current();
        $hadScopeEntry = false;

        if ($scope !== null) {
            $map = $scope->get(self::SCOPE_KEY);
            $hadScopeEntry = $map instanceof WeakMap && isset($map[$this]);
        }

        return [
            'scope' => $scope,
            'hadScopeEntry' => $hadScopeEntry,
            'state' => $this->readState(),
        ];
    }

    /**
     * @internal usado pelo InertiaMiddleware para restaurar o estado da requisição em `finally`
     *
     * @param array{
     *     scope: ?RequestScopeInterface,
     *     hadScopeEntry: bool,
     *     state: array{shared: array<string, mixed>, version: string|Closure|null, rootView: ?Closure}
     * } $snapshot
     */
    public function restore(array $snapshot): void
    {
        $scope = $snapshot['scope'];

        if ($scope !== null) {
            $map = $scope->get(self::SCOPE_KEY);
            if (!$snapshot['hadScopeEntry']) {
                if ($map instanceof WeakMap && isset($map[$this])) {
                    unset($map[$this]);
                }

                return;
            }

            if (!$map instanceof WeakMap) {
                $map = new WeakMap();
                $scope->set(self::SCOPE_KEY, $map);
            }
            $map[$this] = $snapshot['state'];

            return;
        }

        $this->fallbackShared = $snapshot['state']['shared'];
        $this->fallbackVersion = $snapshot['state']['version'];
        $this->fallbackRootView = $snapshot['state']['rootView'];
    }

    /**
     * @return array{shared: array<string, mixed>, version: string|Closure|null, rootView: ?Closure}
     */
    private function readState(): array
    {
        $scope = RequestScopeContext::current();
        if ($scope !== null) {
            $map = $scope->get(self::SCOPE_KEY);
            if ($map instanceof WeakMap && isset($map[$this])) {
                return $map[$this];
            }
        }

        return [
            'shared' => $this->fallbackShared,
            'version' => $this->fallbackVersion,
            'rootView' => $this->fallbackRootView,
        ];
    }

    /**
     * @param array{shared: array<string, mixed>, version: string|Closure|null, rootView: ?Closure} $state
     */
    private function writeState(array $state): void
    {
        $scope = RequestScopeContext::current();
        if ($scope !== null) {
            $map = $scope->get(self::SCOPE_KEY);
            if (!$map instanceof WeakMap) {
                $map = new WeakMap();
                $scope->set(self::SCOPE_KEY, $map);
            }
            $map[$this] = $state;

            return;
        }

        $this->fallbackShared = $state['shared'];
        $this->fallbackVersion = $state['version'];
        $this->fallbackRootView = $state['rootView'];
    }

    /**
     * @param array<string, mixed> $target
     */
    private function setByDot(array &$target, string $key, mixed $value): void
    {
        $segments = explode('.', $key);
        $current = &$target;

        foreach ($segments as $index => $segment) {
            if ($index === count($segments) - 1) {
                $current[$segment] = $value;

                return;
            }

            if (!isset($current[$segment]) || !is_array($current[$segment])) {
                $current[$segment] = [];
            }

            $current = &$current[$segment];
        }
    }

    /**
     * @param array<string, mixed> $source
     */
    private function getByDot(array $source, string $key, mixed $default): mixed
    {
        $current = $source;

        foreach (explode('.', $key) as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return $default;
            }

            $current = $current[$segment];
        }

        return $current;
    }
}
