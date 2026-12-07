<?php
declare(strict_types=1);

namespace NeoFramework\Core\Attributes;

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class OpenApiTag
{
    public function __construct(
        public string $name,
        public ?string $description = null,
    ) {
    }
}
