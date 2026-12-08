<?php
declare(strict_types=1);

namespace NeoFramework\Inertia\Ssr;

/**
 * Contrato de gateway para Server-Side Rendering (SSR) do payload Inertia.
 */
interface SsrGatewayInterface
{
    /**
     * @param array<string, mixed> $page
     */
    public function dispatch(array $page): ?SsrResponse;
}
