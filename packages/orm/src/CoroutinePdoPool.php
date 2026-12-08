<?php

declare(strict_types=1);

namespace Diogodg\Neoorm;

use Closure;
use Diogodg\Neoorm\Transaction\TransactionRegistry;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use SplQueue;
use Swoole\Coroutine\Channel;
use Throwable;

/**
 * Pool de conexões PDO seguro para corrotinas Swoole (`Swoole\Coroutine\Channel`),
 * com fallback em `SplQueue` para ambientes síncronos e testes unitários.
 *
 * Cada corrotina empresta uma conexão exclusiva durante a requisição e a devolve
 * no `Connection::resetAfterRequest()`. Transações abertas esquecidas sofrem
 * rollback automático e conexões com socket quebrado são descartadas sem vazar
 * capacidade do pool.
 */
final class CoroutinePdoPool implements ConnectionPoolInterface
{
    /** @var Closure(): PDO */
    private readonly Closure $factory;
    private ?Channel $channel = null;
    /** @var SplQueue<PDO>|null */
    private ?SplQueue $queue = null;
    private int $created = 0;

    /**
     * @param callable(): PDO $factory
     */
    public function __construct(
        callable $factory,
        private readonly int $maxSize = 16,
        private readonly float $borrowTimeout = 5.0,
    ) {
        if ($maxSize < 1) {
            throw new InvalidArgumentException('Pool maxSize must be at least 1.');
        }
        if ($borrowTimeout <= 0.0) {
            throw new InvalidArgumentException('Pool borrowTimeout must be positive.');
        }

        $this->factory = Closure::fromCallable($factory);
    }

    public function acquire(): PDO
    {
        if (class_exists(Channel::class, false)) {
            $channel = $this->channel ??= new Channel($this->maxSize);
            if ($channel->isEmpty() && $this->created < $this->maxSize) {
                return $this->createConnection();
            }

            $borrowed = $channel->pop($this->borrowTimeout);
            if (!$borrowed instanceof PDO) {
                throw new RuntimeException('Timed out waiting for a PDO connection from CoroutinePdoPool.');
            }

            return $borrowed;
        }

        $queue = $this->queue ??= new SplQueue();
        if (!$queue->isEmpty()) {
            return $queue->dequeue();
        }
        if ($this->created < $this->maxSize) {
            return $this->createConnection();
        }

        throw new RuntimeException('CoroutinePdoPool exhausted in non-coroutine environment.');
    }

    public function release(PDO $pdo): void
    {
        try {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            TransactionRegistry::flush($pdo);
        } catch (PDOException) {
            TransactionRegistry::flush($pdo);
            $this->created = max(0, $this->created - 1);

            return;
        }

        if ($this->channel !== null) {
            $this->channel->push($pdo);

            return;
        }

        $queue = $this->queue ??= new SplQueue();
        $queue->enqueue($pdo);
    }

    public function closeAll(): void
    {
        if ($this->channel !== null) {
            while (!$this->channel->isEmpty()) {
                $pdo = $this->channel->pop(0.001);
                if ($pdo instanceof PDO) {
                    TransactionRegistry::flush($pdo);
                }
            }
            $this->channel->close();
            $this->channel = null;
        }

        if ($this->queue !== null) {
            while (!$this->queue->isEmpty()) {
                $pdo = $this->queue->dequeue();
                TransactionRegistry::flush($pdo);
            }
            $this->queue = null;
        }

        $this->created = 0;
    }

    private function createConnection(): PDO
    {
        $this->created++;
        try {
            return ($this->factory)();
        } catch (Throwable $error) {
            $this->created = max(0, $this->created - 1);

            throw $error;
        }
    }
}
