<?php
declare(strict_types=1);

namespace NeoFramework\Inertia\Props;

use Closure;
use InvalidArgumentException;

/**
 * Prop adiada (Inertia v2): omitida na carga inicial, listada em `deferredProps` e avaliada via partial reload.
 */
final readonly class DeferProp
{
    private Closure $callback;

    public function __construct(
        callable $callback,
        public string $group = 'default',
    ) {
        if ($this->group === '') {
            throw new InvalidArgumentException('DeferProp group cannot be empty.');
        }

        $this->callback = $callback instanceof Closure ? $callback : Closure::fromCallable($callback);
    }

    public function group(): string
    {
        return $this->group;
    }

    public function resolve(): mixed
    {
        return ($this->callback)();
    }

    public function __invoke(): mixed
    {
        return $this->resolve();
    }
}
