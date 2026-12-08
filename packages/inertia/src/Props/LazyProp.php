<?php
declare(strict_types=1);

namespace NeoFramework\Inertia\Props;

use Closure;

/**
 * Prop avaliada sob demanda apenas quando solicitada explicitamente em partial reloads.
 */
final readonly class LazyProp
{
    private Closure $callback;

    public function __construct(callable $callback)
    {
        $this->callback = $callback instanceof Closure ? $callback : Closure::fromCallable($callback);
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
