<?php
declare(strict_types=1);

namespace NeoFramework\Inertia\Props;

/**
 * Prop marcada para mesclagem incremental no cliente (Inertia v2 `mergeProps`).
 */
final readonly class MergeProp
{
    public function __construct(
        private mixed $value,
    ) {
    }

    public function resolve(): mixed
    {
        if (!is_string($this->value) && is_callable($this->value)) {
            return ($this->value)();
        }

        return $this->value;
    }

    public function __invoke(): mixed
    {
        return $this->resolve();
    }
}
