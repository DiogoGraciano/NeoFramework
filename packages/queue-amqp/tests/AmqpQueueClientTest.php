<?php
declare(strict_types=1);

namespace NeoFramework\QueueAmqp\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Testing\FakeClock;
use NeoFramework\QueueAmqp\AmqpChannelInterface;
use NeoFramework\QueueAmqp\AmqpConfig;
use NeoFramework\QueueAmqp\AmqpException;
use NeoFramework\QueueAmqp\AmqpMessage;
use NeoFramework\QueueAmqp\AmqpQueueClient;
use NeoFramework\QueueAmqp\InMemoryAmqpChannel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AmqpQueueClientTest extends TestCase
{
    public function testDeclaresTopologyOncePerQueue(): void
    {
        $inner = new InMemoryAmqpChannel();
        $spy = new class ($inner) implements AmqpChannelInterface {
            /** @var list<string> */
            public array $calls = [];

            public function __construct(private readonly InMemoryAmqpChannel $inner)
            {
            }

            public function declareExchange(string $name, string $type = 'direct', bool $durable = true): void
            {
                $this->calls[] = "exchange:{$name}:{$type}";
                $this->inner->declareExchange($name, $type, $durable);
            }

            public function declareQueue(string $name, bool $durable = true, array $arguments = []): void
            {
                $this->calls[] = "queue:{$name}";
                $this->inner->declareQueue($name, $durable, $arguments);
            }

            public function bindQueue(string $queue, string $exchange, string $routingKey): void
            {
                $this->calls[] = "bind:{$queue}:{$exchange}:{$routingKey}";
                $this->inner->bindQueue($queue, $exchange, $routingKey);
            }

            public function publish(string $exchange, string $routingKey, AmqpMessage $message): void
            {
                $this->inner->publish($exchange, $routingKey, $message);
            }

            public function get(string $queue, bool $autoAck = false): ?AmqpMessage
            {
                return $this->inner->get($queue, $autoAck);
            }

            public function ack(string $deliveryTag): void
            {
                $this->inner->ack($deliveryTag);
            }

            public function nack(string $deliveryTag, bool $requeue = false): void
            {
                $this->inner->nack($deliveryTag, $requeue);
            }

            public function purge(string $queue): int
            {
                return $this->inner->purge($queue);
            }

            public function messageCount(string $queue): int
            {
                return $this->inner->messageCount($queue);
            }

            public function peek(string $queue, int $limit = 10): array
            {
                return $this->inner->peek($queue, $limit);
            }
        };

        $client = new AmqpQueueClient($spy, new AmqpConfig());

        $client->enqueue(new JobEntity('App\\Jobs\\SendMail', ['id' => 1]), 'emails');
        $client->enqueue(new JobEntity('App\\Jobs\\SendMail', ['id' => 2]), 'emails');
        $client->size('emails');

        self::assertSame([
            'exchange:neo.jobs:direct',
            'exchange:neo.jobs.dlx:direct',
            'exchange:neo.jobs.retry:direct',
            'queue:emails',
            'bind:emails:neo.jobs:emails',
            'queue:emails.dlq',
            'bind:emails.dlq:neo.jobs.dlx:emails.dlq',
            'queue:emails.retry',
            'bind:emails.retry:neo.jobs.retry:emails.retry',
        ], $spy->calls);

        self::assertSame([
            'x-dead-letter-exchange' => 'neo.jobs.dlx',
            'x-dead-letter-routing-key' => 'emails.dlq',
        ], $inner->getQueueArguments('emails'));

        self::assertSame([
            'x-dead-letter-exchange' => 'neo.jobs',
            'x-dead-letter-routing-key' => 'emails',
        ], $inner->getQueueArguments('emails.retry'));

        $client->size('billing');
        self::assertCount(15, $spy->calls);
        self::assertTrue($inner->hasQueue('billing'));
        self::assertTrue($inner->hasQueue('billing.dlq'));
        self::assertTrue($inner->hasQueue('billing.retry'));
    }

    public function testEnqueueDequeueAndMarkAsCompletedAcksDeliveryTag(): void
    {
        $clock = new FakeClock(1_000);
        $channel = new InMemoryAmqpChannel($clock);
        $client = new AmqpQueueClient($channel, new AmqpConfig(), $clock);

        $job = new JobEntity('App\\Jobs\\GeneratePdf', ['invoice' => 99]);
        self::assertTrue($client->enqueue($job, 'pdf'));
        self::assertSame('pending', $job->getStatus());
        self::assertSame(1, $client->size('pdf'));

        $dequeued = $client->dequeue('pdf');
        self::assertNotNull($dequeued);
        self::assertSame($job->getId(), $dequeued->getId());
        self::assertSame('App\\Jobs\\GeneratePdf', $dequeued->getClass());
        self::assertSame(['invoice' => 99], $dequeued->getArgs());
        self::assertSame('processing', $dequeued->getStatus());
        self::assertSame(0, $client->size('pdf'));
        self::assertSame(1, $channel->unackedCount());

        self::assertTrue($client->markAsCompleted($dequeued, 'ok'));
        self::assertSame('completed', $dequeued->getStatus());
        self::assertSame('ok', $dequeued->getResult());
        self::assertSame(0, $channel->unackedCount());
        self::assertNull($client->dequeue('pdf'));
    }

    public function testMarkAsFailedRoutesTaggedAndUntaggedJobsToDeadLetterQueue(): void
    {
        $clock = new FakeClock(1_000);
        $channel = new InMemoryAmqpChannel($clock);
        $client = new AmqpQueueClient($channel, new AmqpConfig(), $clock);

        $taggedJob = new JobEntity('App\\Jobs\\SyncOrder', ['order' => 10]);
        $client->enqueue($taggedJob, 'orders');
        $dequeued = $client->dequeue('orders');
        self::assertNotNull($dequeued);

        self::assertTrue($client->markAsFailed($dequeued, 'Timeout connecting to ERP', 'orders'));
        self::assertSame('failed', $dequeued->getStatus());
        self::assertSame('Timeout connecting to ERP', $dequeued->getError());
        self::assertSame(0, $channel->unackedCount());
        self::assertSame(1, $channel->messageCount('orders.dlq'));

        $untaggedJob = new JobEntity('App\\Jobs\\InvalidJob', ['order' => 11]);
        self::assertTrue($client->markAsFailed($untaggedJob, 'Class does not exist', 'orders'));
        self::assertSame(2, $channel->messageCount('orders.dlq'));

        $dlqMessages = $channel->peek('orders.dlq');
        self::assertCount(2, $dlqMessages);
        self::assertSame($taggedJob->getId(), JobEntity::fromJson($dlqMessages[0]->body)->getId());
        self::assertSame('Class does not exist', $dlqMessages[1]->headers['x-error']);
    }

    #[DataProvider('exponentialBackoffProvider')]
    public function testRetryComputesExponentialBackoffWithCap(
        int $baseDelayMs,
        int $maxDelayMs,
        int $explicitAttempts,
        int $expectedExpirationMs,
    ): void {
        $clock = new FakeClock(1_000);
        $channel = new InMemoryAmqpChannel($clock);
        $config = new AmqpConfig(baseRetryDelayMs: $baseDelayMs, maxRetryDelayMs: $maxDelayMs);
        $client = new AmqpQueueClient($channel, $config, $clock);

        $job = new JobEntity('App\\Jobs\\RetryableJob');
        self::assertTrue($client->retry($job, 'default', $explicitAttempts));

        $retryMessages = $channel->peek('default.retry');
        self::assertCount(1, $retryMessages);
        self::assertSame($expectedExpirationMs, $retryMessages[0]->expirationMs);
    }

    /**
     * @return array<string, array{int, int, int, int}>
     */
    public static function exponentialBackoffProvider(): array
    {
        return [
            'attempt 1' => [1000, 300000, 1, 1000],
            'attempt 2' => [1000, 300000, 2, 2000],
            'attempt 3' => [1000, 300000, 3, 4000],
            'attempt 4' => [1000, 300000, 4, 8000],
            'capped at maxRetryDelayMs' => [1000, 10000, 6, 10000],
            'huge attempt avoids overflow' => [1000, 300000, 50, 300000],
        ];
    }

    public function testRetryAcksOldDeliveryTagAndRedeliversAfterTtlExpires(): void
    {
        $clock = new FakeClock(1_000);
        $channel = new InMemoryAmqpChannel($clock);
        $config = new AmqpConfig(baseRetryDelayMs: 1000, maxRetryDelayMs: 5000);
        $client = new AmqpQueueClient($channel, $config, $clock);

        $job = new JobEntity('App\\Jobs\\WebhookCall', ['id' => 7]);
        $client->enqueue($job, 'webhooks');

        $first = $client->dequeue('webhooks');
        self::assertNotNull($first);
        self::assertSame(1, $channel->unackedCount());

        self::assertTrue($client->retry($first, 'webhooks'));
        self::assertSame(0, $channel->unackedCount());
        self::assertSame(1, $first->getAttempts());
        self::assertSame(0, $client->size('webhooks'));
        self::assertSame(1, $channel->messageCount('webhooks.retry'));
        self::assertNull($client->dequeue('webhooks'));

        $clock->advance(1);
        $second = $client->dequeue('webhooks');
        self::assertNotNull($second);
        self::assertSame(1, $second->getAttempts());

        self::assertTrue($client->retry($second, 'webhooks'));
        self::assertSame(2, $second->getAttempts());
        self::assertSame(2000, $channel->peek('webhooks.retry')[0]->expirationMs);

        $clock->advance(1);
        self::assertNull($client->dequeue('webhooks'));

        $clock->advance(1);
        $third = $client->dequeue('webhooks');
        self::assertNotNull($third);
        self::assertSame(2, $third->getAttempts());
        self::assertTrue($client->markAsCompleted($third));
    }

    public function testScheduleJobDelaysFutureJobsAndImmediatelyEnqueuesDueJobs(): void
    {
        $clock = new FakeClock(2_000);
        $channel = new InMemoryAmqpChannel($clock);
        $client = new AmqpQueueClient($channel, new AmqpConfig(), $clock);

        $futureTime = (new DateTimeImmutable())->setTimestamp(2_030);
        $futureJob = new JobEntity('App\\Jobs\\DelayedReport', ['id' => 1], $futureTime);

        self::assertTrue($client->scheduleJob($futureJob, 'reports'));
        self::assertSame('scheduled', $futureJob->getStatus());
        self::assertSame(0, $client->size('reports'));
        self::assertSame(1, $channel->messageCount('reports.retry'));
        self::assertSame(30000, $channel->peek('reports.retry')[0]->expirationMs);
        self::assertSame([], $client->getDueJobs('reports'));

        $clock->advance(29);
        self::assertSame([], $client->getDueJobs('reports'));
        self::assertNull($client->dequeue('reports'));

        $clock->advance(1);
        $due = $client->getDueJobs('reports');
        self::assertCount(1, $due);
        self::assertSame($futureJob->getId(), $due[0]->getId());

        $pastTime = (new DateTimeImmutable())->setTimestamp(1_900);
        $pastJob = new JobEntity('App\\Jobs\\PastJob', ['id' => 2], $pastTime);
        self::assertTrue($client->scheduleJob($pastJob, 'reports'));
        self::assertSame('pending', $pastJob->getStatus());
        self::assertSame(2, $client->size('reports'));

        $dequeued1 = $client->dequeue('reports');
        $dequeued2 = $client->dequeue('reports');
        self::assertNotNull($dequeued1);
        self::assertNotNull($dequeued2);
        self::assertSame($futureJob->getId(), $dequeued1->getId());
        self::assertSame($pastJob->getId(), $dequeued2->getId());
    }

    public function testMigrateScheduledJobsOnlyExpiresTargetQueueAndReturnsCount(): void
    {
        $clock = new FakeClock(5_000);
        $channel = new InMemoryAmqpChannel($clock);
        $client = new AmqpQueueClient($channel, new AmqpConfig(), $clock);

        $emailJob = new JobEntity('App\\Jobs\\Email', [], (new DateTimeImmutable())->setTimestamp(5_010));
        $billingJob = new JobEntity('App\\Jobs\\Billing', [], (new DateTimeImmutable())->setTimestamp(5_010));

        $client->enqueue($emailJob, 'emails');
        $client->enqueue($billingJob, 'billing');

        $clock->advance(10);

        self::assertSame(1, $client->migrateScheduledJobs('emails'));
        self::assertSame(0, $client->migrateScheduledJobs('emails'));
        self::assertSame(1, $client->size('emails'));
        self::assertSame(1, $client->migrateScheduledJobs('billing'));
        self::assertSame(1, $client->size('billing'));
    }

    public function testLockAndUnlockWithClockBasedTtl(): void
    {
        $clock = new FakeClock(1_000);
        $client = new AmqpQueueClient(new InMemoryAmqpChannel($clock), new AmqpConfig(), $clock);

        self::assertTrue($client->lock('job-42', 15));
        self::assertFalse($client->lock('job-42', 15));

        $clock->advance(14);
        self::assertFalse($client->lock('job-42', 15));

        $clock->advance(1);
        self::assertTrue($client->lock('job-42', 30));
        self::assertFalse($client->lock('job-42', 30));

        self::assertTrue($client->unlock('job-42'));
        self::assertTrue($client->lock('job-42', 30));
    }

    public function testGetJobsAndClearPurgeMainAndRetryQueues(): void
    {
        $clock = new FakeClock(1_000);
        $channel = new InMemoryAmqpChannel($clock);
        $client = new AmqpQueueClient($channel, new AmqpConfig(), $clock);

        $job1 = new JobEntity('App\\Jobs\\One');
        $job2 = new JobEntity('App\\Jobs\\Two');
        $job3 = new JobEntity('App\\Jobs\\Three', [], (new DateTimeImmutable())->setTimestamp(1_060));

        $client->enqueue($job1, 'work');
        $client->enqueue($job2, 'work');
        $client->enqueue($job3, 'work');

        $inspected = $client->getJobs('work', 1);
        self::assertCount(1, $inspected);
        self::assertSame($job1->getId(), $inspected[0]->getId());
        self::assertSame(2, $client->size('work'));

        self::assertSame([], $client->getJobs('work', 0));
        self::assertSame(3, $client->clear('work'));
        self::assertSame(0, $client->size('work'));
        self::assertSame(0, $channel->messageCount('work.retry'));
    }

    public function testDequeueNacksMalformedJsonToDlqAndThrowsAmqpException(): void
    {
        $channel = new InMemoryAmqpChannel();
        $client = new AmqpQueueClient($channel);

        $client->size('broken');
        $channel->publish('neo.jobs', 'broken', new AmqpMessage('{not-valid-json'));

        try {
            $client->dequeue('broken');
            self::fail('Expected AmqpException on malformed payload.');
        } catch (AmqpException) {
            self::assertSame(0, $channel->unackedCount());
            self::assertSame(1, $channel->messageCount('broken.dlq'));
        }
    }

    public function testInMemoryChannelRequeueAndExchangeRoutingModes(): void
    {
        $channel = new InMemoryAmqpChannel();
        $channel->declareExchange('events.topic', 'topic');
        $channel->declareExchange('events.fanout', 'fanout');
        $channel->declareQueue('q.orders');
        $channel->declareQueue('q.audit');
        $channel->bindQueue('q.orders', 'events.topic', 'orders.*');
        $channel->bindQueue('q.audit', 'events.fanout', '');

        $channel->publish('events.topic', 'orders.created', new AmqpMessage('order-1'));
        $channel->publish('events.topic', 'users.created', new AmqpMessage('ignored'));
        $channel->publish('events.fanout', 'anything', new AmqpMessage('audit-1'));

        self::assertSame(1, $channel->messageCount('q.orders'));
        self::assertSame(1, $channel->messageCount('q.audit'));

        $msg = $channel->get('q.orders');
        self::assertNotNull($msg);
        $channel->nack($msg->deliveryTag, true);

        self::assertSame(1, $channel->messageCount('q.orders'));
        $requeued = $channel->get('q.orders', true);
        self::assertNotNull($requeued);
        self::assertSame('order-1', $requeued->body);
    }

    public function testValidationGuardsOnConfigAndClientArguments(): void
    {
        $client = new AmqpQueueClient(new InMemoryAmqpChannel());

        $this->expectException(InvalidArgumentException::class);
        $client->lock('', 10);
    }

    public function testConfigRejectsInvalidParameters(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AmqpConfig(prefetchCount: 0);
    }
}
