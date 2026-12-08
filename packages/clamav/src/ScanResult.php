<?php
declare(strict_types=1);

namespace NeoFramework\ClamAv;

/**
 * Resultado imutável de uma inspeção realizada pelo daemon clamd.
 */
final readonly class ScanResult
{
    public function __construct(
        public bool $clean,
        public ?string $signature = null,
        public string $rawResponse = '',
    ) {
    }
}
