<?php
declare(strict_types=1);

namespace NeoFramework\Core\Attributes;

#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class OpenApiResponse
{
    /** @param class-string|null $schema */
    public function __construct(
        public int $status = 200,
        public string $description = 'OK',
        public ?string $schema = null,
        public bool $isList = false,
        public string $contentType = 'application/json',
    ) {
    }
}
