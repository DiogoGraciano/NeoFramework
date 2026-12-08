<?php
declare(strict_types=1);

namespace NeoFramework\QueueAmqp;

use InvalidArgumentException;
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Jobs\Interfaces\Client;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use Throwable;

/**
 * Driver de filas AMQP/RabbitMQ compatível com `NeoFramework\Core\Jobs\Interfaces\Client`.
 *
 * Declara automaticamente a topologia completa por fila (`<queue>`, `<queue>.dlq`
 * e `<queue>.retry`) com roteamento por Dead-Letter Exchange (DLX) e retentativas
 * exponenciais baseadas em TTL por mensagem.
 */
final class AmqpQueueClient implements Client
{
    private bool $exchangesDeclared = false;

    /** @var array<string, true> */
    private array $declaredQueues = [];

    /** @var array<string, string> */
    private array $deliveryTags = [];

    /** @var array<string, int> */
    private array $locks = [];

    public function __construct(
        private readonly AmqpChannelInterface $channel,
        private readonly AmqpConfig $config = new AmqpConfig(),
        private readonly ClockInterface $clock = new SystemClock(),
    ) {
    }

    public function channel(): AmqpChannelInterface
    {
        return $this->channel;
    }

    public function config(): AmqpConfig
    {
        return $this->config;
    }

    public function enqueue(JobEntity $job, string $queue = 'default'): bool
    {
        $this->ensureTopology($queue);

        $schedule = $job->getSchedule();
        if ($schedule !== null && $schedule->getTimestamp() > $this->clock->now()) {
            return $this->scheduleJob($job, $queue);
        }

        $job->setStatus('pending');
        $this->channel->publish(
            $this->config->exchange,
            $queue,
            new AmqpMessage(
                body: $job->toJson(),
                headers: $this->headersForJob($job, $queue),
                routingKey: $queue,
            ),
        );

        return true;
    }

    public function dequeue(string $queue = 'default'): ?JobEntity
    {
        $this->ensureTopology($queue);

        $message = $this->channel->get($queue, false);
        if ($message === null) {
            return null;
        }

        try {
            $job = JobEntity::fromJson($message->body);
        } catch (Throwable $e) {
            if ($message->deliveryTag !== '') {
                $this->channel->nack($message->deliveryTag, false);
            }

            throw new AmqpException('Failed to decode AMQP job payload: ' . $e->getMessage(), 0, $e);
        }

        $job->setStatus('processing');

        if ($message->deliveryTag !== '') {
            $this->deliveryTags[$job->getId()] = $message->deliveryTag;
        }

        return $job;
    }

    public function size(string $queue = 'default'): int
    {
        $this->ensureTopology($queue);

        return $this->channel->messageCount($queue);
    }

    public function clear(string $queue = 'default'): int
    {
        $this->ensureTopology($queue);

        return $this->channel->purge($queue) + $this->channel->purge($queue . '.retry');
    }

    /**
     * @return list<JobEntity>
     */
    public function getJobs(string $queue = 'default', int $limit = 10): array
    {
        $this->ensureTopology($queue);
        if ($limit <= 0) {
            return [];
        }

        return $this->decodeMessages($this->channel->peek($queue, $limit));
    }

    public function lock(string $jobId, int $ttl = 60): bool
    {
        if ($jobId === '') {
            throw new InvalidArgumentException('Job ID cannot be empty.');
        }
        if ($ttl < 1) {
            throw new InvalidArgumentException('Lock TTL must be at least 1 second.');
        }

        $now = $this->clock->now();
        if (isset($this->locks[$jobId]) && $this->locks[$jobId] > $now) {
            return false;
        }

        $this->locks[$jobId] = $now + $ttl;

        return true;
    }

    public function unlock(string $jobId): bool
    {
        unset($this->locks[$jobId]);

        return true;
    }

    public function retry(JobEntity $job, string $queue = 'default', int $attempts = 0): bool
    {
        $this->ensureTopology($queue);

        if ($attempts > 0) {
            $job->setAttempts($attempts);
        } else {
            $job->incrementAttempts();
        }

        $job->setStatus('pending');

        $expirationMs = $this->computeRetryDelayMs($job->getAttempts());
        $deliveryTag = $this->deliveryTags[$job->getId()] ?? null;
        if ($deliveryTag !== null) {
            unset($this->deliveryTags[$job->getId()]);
            $this->channel->ack($deliveryTag);
        }

        $retryQueue = $queue . '.retry';
        $this->channel->publish(
            $this->config->retryExchange,
            $retryQueue,
            new AmqpMessage(
                body: $job->toJson(),
                headers: $this->headersForJob($job, $queue, ['x-retry-attempt' => $job->getAttempts()]),
                expirationMs: $expirationMs,
                routingKey: $retryQueue,
            ),
        );

        return true;
    }

    public function scheduleJob(JobEntity $job, string $queue = 'default'): bool
    {
        $this->ensureTopology($queue);

        $schedule = $job->getSchedule();
        $now = $this->clock->now();
        $scheduleTs = $schedule?->getTimestamp();

        if ($scheduleTs !== null && $scheduleTs > $now) {
            $expirationMs = max(0, ($scheduleTs - $now) * 1000);
            $job->setStatus('scheduled');
            $retryQueue = $queue . '.retry';

            $this->channel->publish(
                $this->config->retryExchange,
                $retryQueue,
                new AmqpMessage(
                    body: $job->toJson(),
                    headers: $this->headersForJob($job, $queue, ['x-scheduled-at' => $scheduleTs]),
                    expirationMs: $expirationMs,
                    routingKey: $retryQueue,
                ),
            );

            return true;
        }

        $job->setStatus('pending');
        $this->channel->publish(
            $this->config->exchange,
            $queue,
            new AmqpMessage(
                body: $job->toJson(),
                headers: $this->headersForJob($job, $queue),
                routingKey: $queue,
            ),
        );

        return true;
    }

    /**
     * @return list<JobEntity>
     */
    public function getDueJobs(string $queue = 'default'): array
    {
        $this->ensureTopology($queue);

        $now = $this->clock->now();
        $due = [];
        $seen = [];

        foreach ([$queue, $queue . '.retry'] as $targetQueue) {
            foreach ($this->decodeMessages($this->channel->peek($targetQueue, 1000)) as $job) {
                $schedule = $job->getSchedule();
                if ($schedule === null || $schedule->getTimestamp() > $now) {
                    continue;
                }
                if (isset($seen[$job->getId()])) {
                    continue;
                }
                $seen[$job->getId()] = true;
                $due[] = $job;
            }
        }

        return $due;
    }

    public function migrateScheduledJobs(string $queue = 'default'): int
    {
        $this->ensureTopology($queue);

        if ($this->channel instanceof InMemoryAmqpChannel) {
            return $this->channel->expireMessages($queue . '.retry');
        }

        return 0;
    }

    public function markAsCompleted(JobEntity $job, ?string $result = null): bool
    {
        $job->setStatus('completed');
        if ($result !== null) {
            $job->setResult($result);
        }

        $deliveryTag = $this->deliveryTags[$job->getId()] ?? null;
        if ($deliveryTag !== null) {
            unset($this->deliveryTags[$job->getId()]);
            $this->channel->ack($deliveryTag);
        }

        return true;
    }

    public function markAsFailed(JobEntity $job, string $error, string $queue = 'default'): bool
    {
        $this->ensureTopology($queue);

        $job->setStatus('failed');
        $job->setError($error);

        $deliveryTag = $this->deliveryTags[$job->getId()] ?? null;
        if ($deliveryTag !== null) {
            unset($this->deliveryTags[$job->getId()]);
            $this->channel->nack($deliveryTag, false);

            return true;
        }

        $dlq = $queue . '.dlq';
        $this->channel->publish(
            $this->config->deadLetterExchange,
            $dlq,
            new AmqpMessage(
                body: $job->toJson(),
                headers: $this->headersForJob($job, $queue, ['x-error' => $error]),
                routingKey: $dlq,
            ),
        );

        return true;
    }

    private function ensureTopology(string $queue): void
    {
        if ($queue === '') {
            throw new InvalidArgumentException('Queue name cannot be empty.');
        }

        if (!$this->exchangesDeclared) {
            $this->channel->declareExchange($this->config->exchange, 'direct', $this->config->durable);
            $this->channel->declareExchange($this->config->deadLetterExchange, 'direct', $this->config->durable);
            $this->channel->declareExchange($this->config->retryExchange, 'direct', $this->config->durable);
            $this->exchangesDeclared = true;
        }

        if (isset($this->declaredQueues[$queue])) {
            return;
        }

        $dlq = $queue . '.dlq';
        $retryQueue = $queue . '.retry';

        $this->channel->declareQueue($queue, $this->config->durable, [
            'x-dead-letter-exchange' => $this->config->deadLetterExchange,
            'x-dead-letter-routing-key' => $dlq,
        ]);
        $this->channel->bindQueue($queue, $this->config->exchange, $queue);

        $this->channel->declareQueue($dlq, $this->config->durable);
        $this->channel->bindQueue($dlq, $this->config->deadLetterExchange, $dlq);

        $this->channel->declareQueue($retryQueue, $this->config->durable, [
            'x-dead-letter-exchange' => $this->config->exchange,
            'x-dead-letter-routing-key' => $queue,
        ]);
        $this->channel->bindQueue($retryQueue, $this->config->retryExchange, $retryQueue);

        $this->declaredQueues[$queue] = true;
    }

    private function computeRetryDelayMs(int $attempts): int
    {
        $exponent = max(0, $attempts - 1);
        $rawDelay = $exponent >= 30
            ? (float) $this->config->maxRetryDelayMs
            : (float) $this->config->baseRetryDelayMs * (2 ** $exponent);

        return (int) min((float) $this->config->maxRetryDelayMs, $rawDelay);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function headersForJob(JobEntity $job, string $queue, array $extra = []): array
    {
        return array_merge([
            'x-job-id' => $job->getId(),
            'x-job-class' => $job->getClass(),
            'x-queue' => $queue,
        ], $extra);
    }

    /**
     * @param list<AmqpMessage> $messages
     * @return list<JobEntity>
     */
    private function decodeMessages(array $messages): array
    {
        $jobs = [];
        foreach ($messages as $message) {
            try {
                $jobs[] = JobEntity::fromJson($message->body);
            } catch (Throwable) {
                continue;
            }
        }

        return $jobs;
    }
}
