<?php
declare(strict_types=1);

namespace NeoFramework\Inertia\Props;

/**
 * Prop sempre avaliada e incluída na resposta, mesmo em partial reloads que não a solicitem.
 */
final readonly class AlwaysProp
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
