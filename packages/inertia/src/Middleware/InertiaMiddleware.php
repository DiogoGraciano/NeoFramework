<?php
declare(strict_types=1);

namespace NeoFramework\Inertia\Middleware;

use Closure;
use NeoFramework\Core\Response;
use NeoFramework\Inertia\Inertia;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Middleware PSR-15 do protocolo Inertia.js.
 *
 * Aplica props compartilhadas, versão e root view no `Inertia`, adiciona `Vary: X-Inertia`,
 * devolve `409 Conflict` com `X-Inertia-Location` em mismatch de versão em requisições `GET`,
 * converte `302` em `303` para `PUT`/`PATCH`/`DELETE` e restaura o estado em `finally`.
 */
final class InertiaMiddleware implements MiddlewareInterface
{
    private readonly ?Closure $sharedCallback;
    private readonly ?Closure $versionCallback;
    private readonly ?Closure $rootView;

    /**
     * @param (callable(ServerRequestInterface): array<string, mixed>)|null                     $sharedCallback
     * @param (callable(ServerRequestInterface): string)|null                                   $versionCallback
     * @param (callable(array<string, mixed>, string, string, array<string, mixed>): string)|null $rootView
     */
    public function __construct(
        private readonly Inertia $inertia,
        ?callable $sharedCallback = null,
        ?callable $versionCallback = null,
        ?callable $rootView = null,
    ) {
        $this->sharedCallback = $sharedCallback !== null ? Closure::fromCallable($sharedCallback) : null;
        $this->versionCallback = $versionCallback !== null ? Closure::fromCallable($versionCallback) : null;
        $this->rootView = $rootView !== null ? Closure::fromCallable($rootView) : null;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $snapshot = $this->inertia->snapshot();

        try {
            if ($this->rootView !== null) {
                $this->inertia->setRootView($this->rootView);
            }

            if ($this->versionCallback !== null) {
                $this->inertia->version((string) ($this->versionCallback)($request));
            }

            $isInertia = Inertia::isInertiaRequest($request);

            if ($isInertia && strtoupper($request->getMethod()) === 'GET') {
                $serverVersion = $this->inertia->getVersion();
                $clientVersion = $request->getHeaderLine('X-Inertia-Version');

                if ($clientVersion !== $serverVersion) {
                    return (new Response(409))
                        ->withHeader('X-Inertia-Location', (string) $request->getUri())
                        ->withHeader('Vary', 'X-Inertia');
                }
            }

            if ($this->sharedCallback !== null) {
                /** @var array<string, mixed> $shared */
                $shared = ($this->sharedCallback)($request);
                if ($shared !== []) {
                    $this->inertia->share($shared);
                }
            }

            $response = $handler->handle($request);

            if (
                $isInertia
                && $response->getStatusCode() === 302
                && in_array(strtoupper($request->getMethod()), ['PUT', 'PATCH', 'DELETE'], true)
            ) {
                $response = $response->withStatus(303);
            }

            return $this->appendVaryHeader($response);
        } finally {
            $this->inertia->restore($snapshot);
        }
    }

    private function appendVaryHeader(ResponseInterface $response): ResponseInterface
    {
        $existing = $response->getHeaderLine('Vary');
        if ($existing === '') {
            return $response->withHeader('Vary', 'X-Inertia');
        }

        $parts = array_map(static fn (string $header): string => strtolower(trim($header)), explode(',', $existing));
        if (in_array('x-inertia', $parts, true)) {
            return $response;
        }

        return $response->withHeader('Vary', $existing . ', X-Inertia');
    }
}
