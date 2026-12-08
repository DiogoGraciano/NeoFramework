<?php
declare(strict_types=1);

namespace NeoFramework\Inertia;

use Closure;
use InvalidArgumentException;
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
use stdClass;

/**
 * Constrói o payload Inertia (`component`, `props`, `url`, `version`, `deferredProps`, `mergeProps`)
 * e produz resposta JSON (`X-Inertia: true`) ou documento HTML inicial (com suporte a Vite e SSR).
 */
final class InertiaResponse
{
    /** @var array<string, mixed> */
    private array $props;

    /** @var array<string, mixed> */
    private array $viewData = [];

    private ?Closure $rootView;
    private ?Closure $headRenderer;
    private int $statusCode = 200;

    /**
     * @param array<string, mixed>                                                                $props
     * @param (callable(array<string, mixed>, string, string, array<string, mixed>): string)|null $rootView
     * @param (callable(array<string, mixed>, ?SsrResponse): string)|null                         $headRenderer
     * @param list<string>                                                                        $viteEntrypoints
     */
    public function __construct(
        private readonly string $component,
        array $props = [],
        private string $version = '',
        ?callable $rootView = null,
        private ?Vite $vite = null,
        ?callable $headRenderer = null,
        private ?SsrGatewayInterface $ssrGateway = null,
        private string $rootElementId = 'app',
        private array $viteEntrypoints = [],
    ) {
        if ($this->component === '') {
            throw new InvalidArgumentException('Inertia component name cannot be empty.');
        }

        if ($this->rootElementId === '') {
            throw new InvalidArgumentException('Inertia root element id cannot be empty.');
        }

        $this->props = $props;
        $this->rootView = $rootView !== null ? Closure::fromCallable($rootView) : null;
        $this->headRenderer = $headRenderer !== null ? Closure::fromCallable($headRenderer) : null;
    }

    public function component(): string
    {
        return $this->component;
    }

    /**
     * @return array<string, mixed>
     */
    public function props(): array
    {
        return $this->props;
    }

    /**
     * @param string|array<string, mixed> $key
     */
    public function with(string|array $key, mixed $value = null): self
    {
        if (is_array($key)) {
            $this->props = array_merge($this->props, $key);

            return $this;
        }

        if (str_contains($key, '.')) {
            $this->setByDot($this->props, $key, $value);

            return $this;
        }

        $this->props[$key] = $value;

        return $this;
    }

    /**
     * @param string|array<string, mixed> $key
     */
    public function withViewData(string|array $key, mixed $value = null): self
    {
        if (is_array($key)) {
            $this->viewData = array_merge($this->viewData, $key);

            return $this;
        }

        $this->viewData[$key] = $value;

        return $this;
    }

    public function withVersion(string $version): self
    {
        $this->version = $version;

        return $this;
    }

    /**
     * @param callable(array<string, mixed>, string, string, array<string, mixed>): string $renderer
     */
    public function withRootView(callable $renderer): self
    {
        $this->rootView = Closure::fromCallable($renderer);

        return $this;
    }

    /**
     * @param callable(array<string, mixed>, ?SsrResponse): string $renderer
     */
    public function withHeadRenderer(callable $renderer): self
    {
        $this->headRenderer = Closure::fromCallable($renderer);

        return $this;
    }

    /**
     * @param list<string> $entrypoints
     */
    public function withVite(?Vite $vite, array $entrypoints = []): self
    {
        $this->vite = $vite;
        if ($entrypoints !== []) {
            $this->viteEntrypoints = $entrypoints;
        }

        return $this;
    }

    public function withSsrGateway(?SsrGatewayInterface $gateway): self
    {
        $this->ssrGateway = $gateway;

        return $this;
    }

    public function withStatus(int $statusCode): self
    {
        if ($statusCode < 100 || $statusCode > 599) {
            throw new InvalidArgumentException("Invalid HTTP status code: {$statusCode}");
        }

        $this->statusCode = $statusCode;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(ServerRequestInterface $request): array
    {
        $isInertia = $this->isInertiaRequest($request);
        $partialComponent = $request->getHeaderLine('X-Inertia-Partial-Component');
        $isPartial = $isInertia && $partialComponent !== '' && $partialComponent === $this->component;

        $only = $isPartial ? $this->parseHeaderList($request, 'X-Inertia-Partial-Data') : [];
        $except = $isPartial ? $this->parseHeaderList($request, 'X-Inertia-Partial-Except') : [];
        $resetProps = $isInertia ? $this->parseHeaderList($request, 'X-Inertia-Reset') : [];

        /** @var array<string, list<string>> $deferredProps */
        $deferredProps = [];
        /** @var list<string> $mergeProps */
        $mergeProps = [];

        $resolvedProps = $this->resolveArrayProps(
            $this->props,
            $only,
            $except,
            $isPartial,
            $resetProps,
            $deferredProps,
            $mergeProps,
        );

        $page = [
            'component' => $this->component,
            'props' => $resolvedProps,
            'url' => $this->resolveUrl($request),
            'version' => $this->version,
        ];

        if ($deferredProps !== []) {
            $page['deferredProps'] = $deferredProps;
        }

        if ($mergeProps !== []) {
            $page['mergeProps'] = $mergeProps;
        }

        return $page;
    }

    public function toResponse(ServerRequestInterface $request): ResponseInterface
    {
        $page = $this->toArray($request);

        if ($this->isInertiaRequest($request)) {
            $jsonPage = $this->prepareForJson($page);

            return Response::fromJson($jsonPage, $this->statusCode)
                ->withHeader('X-Inertia', 'true')
                ->withHeader('Vary', 'X-Inertia');
        }

        $ssr = $this->ssrGateway?->dispatch($this->prepareForJson($page));
        $headHtml = $this->renderHead($page, $ssr);
        $bodyHtml = $this->renderBody($page, $ssr);

        if ($this->rootView !== null) {
            $html = (string) ($this->rootView)($page, $headHtml, $bodyHtml, $this->viewData);
        } else {
            $html = $this->renderDefaultDocument($headHtml, $bodyHtml);
        }

        return Response::fromHtml($html, $this->statusCode)
            ->withHeader('Vary', 'X-Inertia');
    }

    private function isInertiaRequest(ServerRequestInterface $request): bool
    {
        return strtolower($request->getHeaderLine('X-Inertia')) === 'true';
    }

    private function resolveUrl(ServerRequestInterface $request): string
    {
        $uri = $request->getUri();
        $path = $uri->getPath();
        if ($path === '') {
            $path = '/';
        }

        $query = $uri->getQuery();

        return $query !== '' ? $path . '?' . $query : $path;
    }

    /**
     * @param array<string, mixed> $page
     *
     * @return array<string, mixed>
     */
    private function prepareForJson(array $page): array
    {
        if ($page['props'] === []) {
            $page['props'] = new stdClass();
        }

        return $page;
    }

    /**
     * @param array<string, mixed> $page
     */
    private function renderHead(array $page, ?SsrResponse $ssr): string
    {
        $parts = [];

        if ($ssr !== null && $ssr->head !== '') {
            $parts[] = $ssr->head;
        }

        if ($this->headRenderer !== null) {
            $customHead = (string) ($this->headRenderer)($page, $ssr);
            if ($customHead !== '') {
                $parts[] = $customHead;
            }
        }

        if ($this->vite !== null) {
            $viteTags = $this->vite->render($this->viteEntrypoints);
            if ($viteTags !== '') {
                $parts[] = $viteTags;
            }
        }

        return implode("\n", $parts);
    }

    /**
     * @param array<string, mixed> $page
     */
    private function renderBody(array $page, ?SsrResponse $ssr): string
    {
        if ($ssr !== null && $ssr->body !== '') {
            return $ssr->body;
        }

        $encodedPage = json_encode($this->prepareForJson($page), JSON_THROW_ON_ERROR);
        $escapedPage = htmlspecialchars($encodedPage, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $escapedId = htmlspecialchars($this->rootElementId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<div id="' . $escapedId . '" data-page="' . $escapedPage . '"></div>';
    }

    private function renderDefaultDocument(string $headHtml, string $bodyHtml): string
    {
        $headBlock = $headHtml !== '' ? "\n    " . str_replace("\n", "\n    ", $headHtml) : '';

        return "<!DOCTYPE html>\n"
            . "<html lang=\"en\">\n"
            . "<head>\n"
            . "    <meta charset=\"utf-8\">\n"
            . "    <meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">{$headBlock}\n"
            . "</head>\n"
            . "<body>\n"
            . "    {$bodyHtml}\n"
            . "</body>\n"
            . "</html>\n";
    }

    /**
     * @return list<string>
     */
    private function parseHeaderList(ServerRequestInterface $request, string $headerName): array
    {
        $raw = $request->getHeaderLine($headerName);
        if ($raw === '') {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (string $item): string => trim($item), explode(',', $raw)),
            static fn (string $item): bool => $item !== '',
        ));
    }

    /**
     * @param array<array-key, mixed>     $props
     * @param list<string>                $only
     * @param list<string>                $except
     * @param list<string>                $resetProps
     * @param array<string, list<string>> $deferredProps
     * @param list<string>                $mergeProps
     *
     * @return array<array-key, mixed>
     */
    private function resolveArrayProps(
        array $props,
        array $only,
        array $except,
        bool $isPartial,
        array $resetProps,
        array &$deferredProps,
        array &$mergeProps,
        string $prefix = '',
    ): array {
        $resolved = [];

        foreach ($props as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . (string) $key;

            if ($value instanceof AlwaysProp) {
                $resolved[$key] = $this->resolveValue($value->resolve());

                continue;
            }

            if ($value instanceof LazyProp) {
                if ($isPartial && $only !== [] && $this->matchesPath($path, $only) && !$this->matchesPath($path, $except)) {
                    $resolved[$key] = $this->resolveValue($value->resolve());
                }

                continue;
            }

            if ($value instanceof DeferProp) {
                if (!$isPartial) {
                    $deferredProps[$value->group][] = $path;
                } elseif ($only !== [] && $this->matchesPath($path, $only) && !$this->matchesPath($path, $except)) {
                    $resolved[$key] = $this->resolveValue($value->resolve());
                }

                continue;
            }

            if ($value instanceof MergeProp) {
                if ($isPartial && (($only !== [] && !$this->matchesPath($path, $only)) || $this->matchesPath($path, $except))) {
                    continue;
                }

                $resolved[$key] = $this->resolveValue($value->resolve());
                if (!in_array($path, $resetProps, true)) {
                    $mergeProps[] = $path;
                }

                continue;
            }

            if ($isPartial) {
                if ($this->matchesPath($path, $except)) {
                    if (is_array($value)) {
                        $always = $this->resolveAlwaysPropsOnly($value);
                        if ($always !== []) {
                            $resolved[$key] = $always;
                        }
                    }

                    continue;
                }

                if ($only !== []) {
                    $directlyMatched = $this->matchesPath($path, $only);
                    $prefixMatched = !$directlyMatched && $this->hasPrefixIn($path, $only);

                    if (!$directlyMatched && !$prefixMatched) {
                        if (is_array($value)) {
                            $always = $this->resolveAlwaysPropsOnly($value);
                            if ($always !== []) {
                                $resolved[$key] = $always;
                            }
                        }

                        continue;
                    }

                    if ($prefixMatched) {
                        $evaluated = $this->invokeIfClosure($value);
                        if (is_array($evaluated)) {
                            $nested = $this->resolveArrayProps(
                                $evaluated,
                                $only,
                                $except,
                                true,
                                $resetProps,
                                $deferredProps,
                                $mergeProps,
                                $path,
                            );
                            if ($nested !== []) {
                                $resolved[$key] = $nested;
                            }
                        }

                        continue;
                    }

                    $evaluated = $this->invokeIfClosure($value);
                    if (is_array($evaluated)) {
                        $resolved[$key] = $this->resolveArrayProps(
                            $evaluated,
                            $only,
                            $except,
                            true,
                            $resetProps,
                            $deferredProps,
                            $mergeProps,
                            $path,
                        );
                    } else {
                        $resolved[$key] = $evaluated;
                    }

                    continue;
                }

                $evaluated = $this->invokeIfClosure($value);
                if (is_array($evaluated)) {
                    $resolved[$key] = $this->resolveArrayProps(
                        $evaluated,
                        [],
                        $except,
                        true,
                        $resetProps,
                        $deferredProps,
                        $mergeProps,
                        $path,
                    );
                } else {
                    $resolved[$key] = $evaluated;
                }

                continue;
            }

            $evaluated = $this->invokeIfClosure($value);
            if ($evaluated instanceof AlwaysProp || $evaluated instanceof LazyProp || $evaluated instanceof DeferProp || $evaluated instanceof MergeProp) {
                $single = $this->resolveArrayProps(
                    [$key => $evaluated],
                    $only,
                    $except,
                    $isPartial,
                    $resetProps,
                    $deferredProps,
                    $mergeProps,
                    $prefix,
                );
                if (array_key_exists($key, $single)) {
                    $resolved[$key] = $single[$key];
                }

                continue;
            }

            if (is_array($evaluated)) {
                $resolved[$key] = $this->resolveArrayProps(
                    $evaluated,
                    [],
                    [],
                    false,
                    $resetProps,
                    $deferredProps,
                    $mergeProps,
                    $path,
                );
            } else {
                $resolved[$key] = $evaluated;
            }
        }

        return $resolved;
    }

    /**
     * @param array<array-key, mixed> $items
     *
     * @return array<array-key, mixed>
     */
    private function resolveAlwaysPropsOnly(array $items): array
    {
        $found = [];

        foreach ($items as $key => $value) {
            if ($value instanceof AlwaysProp) {
                $found[$key] = $this->resolveValue($value->resolve());
            } elseif (is_array($value)) {
                $nested = $this->resolveAlwaysPropsOnly($value);
                if ($nested !== []) {
                    $found[$key] = $nested;
                }
            }
        }

        return $found;
    }

    private function invokeIfClosure(mixed $value): mixed
    {
        while ($value instanceof Closure || (is_object($value) && is_callable($value))) {
            $value = $value();
        }

        return $value;
    }

    private function resolveValue(mixed $value): mixed
    {
        $value = $this->invokeIfClosure($value);

        if ($value instanceof AlwaysProp || $value instanceof MergeProp || $value instanceof LazyProp || $value instanceof DeferProp) {
            return $this->resolveValue($value->resolve());
        }

        if (!is_array($value)) {
            return $value;
        }

        $resolved = [];
        foreach ($value as $key => $item) {
            $resolved[$key] = $this->resolveValue($item);
        }

        return $resolved;
    }

    /**
     * @param list<string> $paths
     */
    private function matchesPath(string $path, array $paths): bool
    {
        foreach ($paths as $candidate) {
            if ($path === $candidate || str_starts_with($path, $candidate . '.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $paths
     */
    private function hasPrefixIn(string $path, array $paths): bool
    {
        $prefix = $path . '.';
        foreach ($paths as $candidate) {
            if (str_starts_with($candidate, $prefix)) {
                return true;
            }
        }

        return false;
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
}
