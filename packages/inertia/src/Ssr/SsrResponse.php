<?php
declare(strict_types=1);

namespace NeoFramework\Inertia\Ssr;

/**
 * Resposta HTML pré-renderizada pelo servidor SSR do Inertia.
 */
final readonly class SsrResponse
{
    public function __construct(
        public string $head,
        public string $body,
    ) {
    }
}
