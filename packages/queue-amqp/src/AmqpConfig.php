<?php
declare(strict_types=1);

namespace NeoFramework\QueueAmqp;

use InvalidArgumentException;

/**
 * Configuração tipada para topologia, QoS e política de retentativas AMQP.
 */
final readonly class AmqpConfig
{
    public function __construct(
        public string $exchange = 'neo.jobs',
        public string $deadLetterExchange = 'neo.jobs.dlx',
        public string $retryExchange = 'neo.jobs.retry',
        public int $prefetchCount = 1,
        public int $baseRetryDelayMs = 1000,
        public int $maxRetryDelayMs = 300000,
        public bool $durable = true,
    ) {
        if ($this->exchange === '' || $this->deadLetterExchange === '' || $this->retryExchange === '') {
            throw new InvalidArgumentException('AMQP exchange names cannot be empty.');
        }
        if ($this->prefetchCount < 1) {
            throw new InvalidArgumentException('AMQP prefetchCount must be at least 1.');
        }
        if ($this->baseRetryDelayMs < 0) {
            throw new InvalidArgumentException('AMQP baseRetryDelayMs cannot be negative.');
        }
        if ($this->maxRetryDelayMs < 0) {
            throw new InvalidArgumentException('AMQP maxRetryDelayMs cannot be negative.');
        }
    }
}
