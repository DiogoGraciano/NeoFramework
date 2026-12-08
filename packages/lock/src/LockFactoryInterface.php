<?php
declare(strict_types=1);

namespace NeoFramework\Lock;

/** Fábrica de locks e coordenação de tarefas sem sobreposição. */
interface LockFactoryInterface
{
    public function lock(string $name, int $ttlSeconds = 30, ?string $owner = null): LockInterface;

    /**
     * Executa o callback apenas quando o lock puder ser adquirido, liberando ao concluir.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function withoutOverlapping(string $name, callable $callback, int $ttlSeconds = 60): mixed;
}
