<?php
declare(strict_types=1);

namespace NeoFramework\Lock;

use NeoFramework\Lock\Exceptions\LockAcquisitionException;

/** Contrato de um lock exclusivo com tempo de vida e propriedade verificável. */
interface LockInterface
{
    public function acquire(): bool;

    public function block(int $waitSeconds, int $sleepMs = 50): bool;

    public function release(): bool;

    public function forceRelease(): void;

    public function refresh(int $ttlSeconds): bool;

    public function isOwnedByCurrentProcess(): bool;

    public function owner(): string;

    public function key(): string;

    /**
     * Adquire o lock, executa o callback e garante a liberação no bloco finally.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     *
     * @throws LockAcquisitionException
     */
    public function get(callable $callback): mixed;
}
