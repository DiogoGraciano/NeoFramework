<?php
declare(strict_types=1);

namespace NeoFramework\Features\Attributes;

use InvalidArgumentException;

/** Marks a controller or action as gated behind a feature flag. */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class Feature
{
    public function __construct(
        public string $name,
        public int $statusWhenDisabled = 404,
        public string $message = 'Feature not available',
    ) {
        if ($name === '') {
            throw new InvalidArgumentException('Feature name cannot be empty.');
        }
        if ($statusWhenDisabled < 100 || $statusWhenDisabled > 599) {
            throw new InvalidArgumentException("Invalid HTTP status code: {$statusWhenDisabled}.");
        }
    }
}
