<?php
declare(strict_types=1);

namespace NeoFramework\Core\OpenApi;

final readonly class OpenApiInfo
{
    /** @param list<array{url:string, description?:string}> $servers */
    public function __construct(
        public string $title = 'NeoFramework API',
        public string $version = '1.0.0',
        public ?string $description = null,
        public array $servers = [],
    ) {
    }
}
