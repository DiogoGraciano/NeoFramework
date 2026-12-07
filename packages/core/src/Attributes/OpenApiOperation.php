<?php
declare(strict_types=1);

namespace NeoFramework\Core\Attributes;

#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class OpenApiOperation
{
    /** @param list<string> $tags */
    public function __construct(
        public ?string $summary = null,
        public ?string $description = null,
        public array $tags = [],
        public bool $deprecated = false,
        public ?string $operationId = null,
    ) {
    }
}
