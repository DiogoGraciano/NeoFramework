<?php
declare(strict_types=1);

namespace NeoFramework\QueueDatabase\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use NeoFramework\Core\Abstract\Job;
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Jobs\JobProcessor;
use NeoFramework\Core\Testing\FakeClock;
use NeoFramework\QueueDatabase\BackoffStrategy;
use NeoFramework\QueueDatabase\DatabaseQueueClient;
use NeoFramework\QueueDatabase\FailedJobRecord;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DatabaseQueueClientTest extends TestCase
{
    private ?string $sqliteFile = null;

    protected function tearDown(): void
    {
        if ($this->sqliteFile !== null && is_file($this->sqliteFile)) {
            @unlink($this->sqliteFile);
        }
        SampleProcessorJob::reset();
        parent::tearDown();
    }

    public function testEnsureSchemaIsIdempotentAndGeneratesPortableDdl(): void
    {
        $pdo = $this->memoryPdo();
        $client = new DatabaseQueueClient($pdo);
        $client->ensureSchema();
        $client->ensureSchema();

        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        self::assertContains('neo_jobs', $tables);
        self::assertContains('neo_failed_jobs', $tables);
        self::assertContains('neo_job_locks', $tables);

        $pgsqlDdl = implode("\n", DatabaseQueueClient::schemaStatements('pgsql'));
        self::assertStringContainsString('BIGSERIAL PRIMARY KEY', $pgsqlDdl);
        self::assertStringContainsString('CREATE UNIQUE INDEX IF NOT EXISTS', $pgsqlDdl);

        $mysqlDdl = implode("\n", DatabaseQueueClient::schemaStatements('mysql'));
        self::assertStringContainsString('AUTO_INCREMENT PRIMARY KEY', $mysqlDdl);
        self::assertStringContainsString('ENGINE=InnoDB', $mysqlDdl);

        $sqliteDdl = implode("\n", DatabaseQueueClient::schemaStatements('sqlite'));
        self::assertStringContainsString('INTEGER PRIMARY KEY AUTOINCREMENT', $sqliteDdl);

        $this->expectException(InvalidArgumentException::class);
        DatabaseQueueClient::schemaStatements('sqlsrv');
    }

    public function testRejectsInvalidDriverOrTableName(): void
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('getAttribute')->willReturn('oci');

        $this->expectException(InvalidArgumentException::class);
        new DatabaseQueueClient($pdo);
    }

    public function testRejectsInvalidTableIdentifier(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DatabaseQueueClient($this->memoryPdo(), jobsTable: 'bad-table;drop');
    }

    public function testEnqueueDequeueSizeGetJobsAndClearMaintainFifoAndQueueIsolation(): void
    {
        $clock = new FakeClock(1_700_000_000);
        $client = new DatabaseQueueClient($this->memoryPdo(), clock: $clock);
        $client->ensureSchema();

        $job1 = new JobEntity('App\\Jobs\\FirstJob', ['id' => 1]);
        $job2 = new JobEntity('App\\Jobs\\SecondJob', ['id' => 2]);
        $job3 = new JobEntity('App\\Jobs\\OtherQueueJob', ['id' => 3]);

        self::assertTrue($client->enqueue($job1));
        self::assertTrue($client->enqueue($job2));
        self::assertTrue($client->enqueue($job3, 'emails'));

        self::assertSame(2, $client->size());
        self::assertSame(1, $client->size('emails'));

        $peeked = $client->getJobs('default', 1);
        self::assertCount(1, $peeked);
        self::assertSame($job1->getId(), $peeked[0]->getId());
        self::assertSame(2, $client->size());
        self::assertSame([], $client->getJobs('default', 0));

        $first = $client->dequeue();
        self::assertInstanceOf(JobEntity::class, $first);
        self::assertSame($job1->getId(), $first->getId());
        self::assertSame('processing', $first->getStatus());
        self::assertSame(['id' => 1], $first->getArgs());
        self::assertSame(1, $client->size());

        $second = $client->dequeue();
        self::assertInstanceOf(JobEntity::class, $second);
        self::assertSame($job2->getId(), $second->getId());
        self::assertSame(0, $client->size());
        self::assertNull($client->dequeue());

        self::assertSame(1, $client->size('emails'));
        self::assertSame(1, $client->clear('emails'));
        self::assertSame(0, $client->size('emails'));
        self::assertNull($client->dequeue('emails'));
    }

    public function testEnqueueFutureScheduleDelegatesAndDueScheduledJobsMigrateAndDequeue(): void
    {
        $clock = new FakeClock(1_000);
        $client = new DatabaseQueueClient($this->memoryPdo(), clock: $clock);
        $client->ensureSchema();

        $futureJob = new JobEntity('App\\Jobs\\FutureJob', ['step' => 'later'], new DateTimeImmutable('@1060'));
        $duePastJob = new JobEntity('App\\Jobs\\PastJob', ['step' => 'past'], new DateTimeImmutable('@950'));

        self::assertTrue($client->enqueue($futureJob, 'billing'));
        self::assertSame('scheduled', $futureJob->getStatus());
        self::assertSame(0, $client->size('billing'));
        self::assertSame([], $client->getDueJobs('billing'));
        self::assertNull($client->dequeue('billing'));

        self::assertTrue($client->scheduleJob($duePastJob, 'billing'));
        self::assertSame(0, $client->size('billing'));
        $due = $client->getDueJobs('billing');
        self::assertCount(1, $due);
        self::assertSame($duePastJob->getId(), $due[0]->getId());

        self::assertSame(1, $client->migrateScheduledJobs('billing'));
        self::assertSame(1, $client->size('billing'));
        self::assertSame([], $client->getDueJobs('billing'));

        // Future job becomes due when clock reaches 1060, and dequeue picks it directly even without migrate.
        $clock->set(1_060);
        self::assertCount(1, $client->getDueJobs('billing'));

        $first = $client->dequeue('billing');
        $second = $client->dequeue('billing');
        self::assertSame($duePastJob->getId(), $first?->getId());
        self::assertSame($futureJob->getId(), $second?->getId());

        // clear deletes both pending and scheduled jobs in that queue.
        $client->enqueue(new JobEntity('App\\Jobs\\A'));
        $client->enqueue(new JobEntity('App\\Jobs\\B', [], new DateTimeImmutable('@2000')));
        self::assertSame(2, $client->clear('default'));
        self::assertSame(0, $client->size('default'));
    }

    public function testLockRespectsTtlExpiryAndUnlockViaFakeClock(): void
    {
        $clock = new FakeClock(500);
        $client = new DatabaseQueueClient($this->memoryPdo(), clock: $clock);
        $client->ensureSchema();

        self::assertTrue($client->lock('job-42', 15));
        self::assertFalse($client->lock('job-42', 15));

        $clock->advance(14);
        self::assertFalse($client->lock('job-42', 15));

        $clock->advance(1);
        self::assertTrue($client->lock('job-42', 30));
        self::assertFalse($client->lock('job-42', 30));

        self::assertTrue($client->unlock('job-42'));
        self::assertFalse($client->unlock('job-42'));
        self::assertFalse($client->unlock(''));
        self::assertTrue($client->lock('job-42', 30));
    }

    public function testLockRejectsEmptyIdAndNonPositiveTtl(): void
    {
        $client = new DatabaseQueueClient($this->memoryPdo());
        $client->ensureSchema();

        try {
            $client->lock('', 10);
            self::fail('Expected InvalidArgumentException for empty job id.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        $client->lock('job-1', 0);
    }

    public function testWorksInsideCallerManagedTransaction(): void
    {
        $pdo = $this->memoryPdo();
        $client = new DatabaseQueueClient($pdo, clock: new FakeClock(700));
        $client->ensureSchema();

        $pdo->beginTransaction();
        $job = new JobEntity('App\\Jobs\\TxJob');
        self::assertTrue($client->enqueue($job));
        $claimed = $client->dequeue();
        self::assertSame($job->getId(), $claimed?->getId());
        self::assertTrue($client->markAsCompleted($claimed, 'tx-ok'));
        $pdo->commit();

        self::assertSame(0, $client->size());
    }

    public function testRetryUsesBackoffStrategyAndFakeClock(): void
    {
        $clock = new FakeClock(1_000);
        $backoff = BackoffStrategy::exponential(baseSeconds: 10, multiplier: 2.0, maxSeconds: 30);
        $client = new DatabaseQueueClient($this->memoryPdo(), $backoff, $clock);
        $client->ensureSchema();

        $job = new JobEntity('App\\Jobs\\FlakyJob', ['x' => 1]);
        $client->enqueue($job);
        $dequeued = $client->dequeue();
        self::assertInstanceOf(JobEntity::class, $dequeued);

        // Attempt 1 -> 10s delay
        self::assertTrue($client->retry($dequeued));
        self::assertSame(1, $dequeued->getAttempts());
        self::assertSame('scheduled', $dequeued->getStatus());
        self::assertSame(0, $client->size());
        self::assertNull($client->dequeue());

        $clock->advance(9);
        self::assertNull($client->dequeue());

        $clock->advance(1);
        $retried1 = $client->dequeue();
        self::assertInstanceOf(JobEntity::class, $retried1);
        self::assertSame(1, $retried1->getAttempts());

        // Attempt 2 -> 20s delay
        self::assertTrue($client->retry($retried1));
        self::assertSame(2, $retried1->getAttempts());
        $clock->advance(19);
        self::assertNull($client->dequeue());
        $clock->advance(1);

        $retried2 = $client->dequeue();
        self::assertInstanceOf(JobEntity::class, $retried2);
        self::assertSame(2, $retried2->getAttempts());

        // Explicit attempts = 5 -> 10 * 2^4 = 160, capped at 30s
        self::assertTrue($client->retry($retried2, 'default', 5));
        self::assertSame(5, $retried2->getAttempts());
        $clock->advance(29);
        self::assertNull($client->dequeue());
        $clock->advance(1);

        $retried5 = $client->dequeue();
        self::assertSame(5, $retried5?->getAttempts());
    }

    public function testRetryWithZeroBackoffPlacesJobBehindOtherPendingJobs(): void
    {
        $clock = new FakeClock(2_000);
        $client = new DatabaseQueueClient($this->memoryPdo(), clock: $clock);
        $client->ensureSchema();

        $job1 = new JobEntity('App\\Jobs\\One');
        $job2 = new JobEntity('App\\Jobs\\Two');
        $client->enqueue($job1);
        $client->enqueue($job2);

        $dequeued1 = $client->dequeue();
        self::assertSame($job1->getId(), $dequeued1?->getId());

        self::assertTrue($client->retry($dequeued1));
        self::assertSame(1, $dequeued1->getAttempts());
        self::assertSame('pending', $dequeued1->getStatus());
        self::assertSame(2, $client->size());

        self::assertSame($job2->getId(), $client->dequeue()?->getId());
        self::assertSame($job1->getId(), $client->dequeue()?->getId());
    }

    public function testMarkAsCompletedAndDlqLifecycleFailedJobsRetryFailedFlushFailed(): void
    {
        $clock = new FakeClock(5_000);
        $pdo = $this->memoryPdo();
        $client = new DatabaseQueueClient($pdo, clock: $clock);
        $client->ensureSchema();

        $doneJob = new JobEntity('App\\Jobs\\DoneJob');
        $client->enqueue($doneJob);
        $dequeuedDone = $client->dequeue();
        self::assertInstanceOf(JobEntity::class, $dequeuedDone);
        self::assertTrue($client->lock($dequeuedDone->getId(), 60));

        self::assertTrue($client->markAsCompleted($dequeuedDone, 'ok-42'));
        self::assertSame('completed', $dequeuedDone->getStatus());
        self::assertSame('ok-42', $dequeuedDone->getResult());
        // Active lock was cleaned up on completion.
        self::assertTrue($client->lock($dequeuedDone->getId(), 60));

        $failA = new JobEntity('App\\Jobs\\FailA', ['n' => 1]);
        $failB = new JobEntity('App\\Jobs\\FailB', ['n' => 2]);
        $client->enqueue($failA, 'emails');
        $client->enqueue($failB, 'billing');

        $dequeuedA = $client->dequeue('emails');
        self::assertInstanceOf(JobEntity::class, $dequeuedA);
        $dequeuedA->setAttempts(3);
        self::assertTrue($client->markAsFailed($dequeuedA, 'SMTP timeout', 'emails'));

        $clock->advance(10);
        $dequeuedB = $client->dequeue('billing');
        self::assertInstanceOf(JobEntity::class, $dequeuedB);
        $dequeuedB->setAttempts(2);
        self::assertTrue($client->markAsFailed($dequeuedB, 'Card declined', 'billing'));

        $allFailed = $client->failedJobs();
        self::assertCount(2, $allFailed);
        self::assertContainsOnlyInstancesOf(FailedJobRecord::class, $allFailed);
        self::assertSame($failB->getId(), $allFailed[0]->id);
        self::assertSame('Card declined', $allFailed[0]->error);
        self::assertSame(5_010, $allFailed[0]->failedAt);
        self::assertSame('billing', $allFailed[0]->queue);

        $hydrated = $allFailed[0]->toJobEntity();
        self::assertSame($failB->getId(), $hydrated->getId());
        self::assertSame(['n' => 2], $hydrated->getArgs());
        self::assertSame('failed', $hydrated->getStatus());
        self::assertSame('Card declined', $hydrated->getError());

        $emailFailed = $client->failedJobs('emails', 10);
        self::assertCount(1, $emailFailed);
        self::assertSame($failA->getId(), $emailFailed[0]->id);

        self::assertFalse($client->retryFailed('non-existent-id'));
        self::assertTrue($client->retryFailed($failA->getId()));
        self::assertCount(0, $client->failedJobs('emails'));
        self::assertSame(1, $client->size('emails'));

        $requeued = $client->dequeue('emails');
        self::assertInstanceOf(JobEntity::class, $requeued);
        self::assertSame($failA->getId(), $requeued->getId());
        self::assertSame(0, $requeued->getAttempts());
        self::assertNull($requeued->getError());

        self::assertSame(1, $client->flushFailed('billing'));
        self::assertSame([], $client->failedJobs());

        $client->markAsFailed(new JobEntity('App\\Jobs\\FailC'), 'err-c', 'default');
        $client->markAsFailed(new JobEntity('App\\Jobs\\FailD'), 'err-d', 'emails');
        self::assertSame(2, $client->flushFailed());
        self::assertSame([], $client->failedJobs());
    }

    public function testCrossConnectionContentionOnSqliteFile(): void
    {
        $this->sqliteFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'neoframework-queue-db-' . bin2hex(random_bytes(6)) . '.sqlite';

        $pdoA = new PDO('sqlite:' . $this->sqliteFile);
        $pdoA->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdoB = new PDO('sqlite:' . $this->sqliteFile);
        $pdoB->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $clock = new FakeClock(10_000);
        $clientA = new DatabaseQueueClient($pdoA, clock: $clock);
        $clientB = new DatabaseQueueClient($pdoB, clock: $clock);

        $clientA->ensureSchema();

        $job1 = new JobEntity('App\\Jobs\\One');
        $job2 = new JobEntity('App\\Jobs\\Two');
        $clientA->enqueue($job1);
        $clientA->enqueue($job2);

        $claimedA = $clientA->dequeue();
        $claimedB = $clientB->dequeue();
        $claimedC = $clientA->dequeue();

        self::assertSame($job1->getId(), $claimedA?->getId());
        self::assertSame($job2->getId(), $claimedB?->getId());
        self::assertNull($claimedC);

        self::assertTrue($clientA->lock('shared-lock', 30));
        self::assertFalse($clientB->lock('shared-lock', 30));
        self::assertTrue($clientA->unlock('shared-lock'));
        self::assertTrue($clientB->lock('shared-lock', 30));
    }

    public function testIntegrationWithCoreJobProcessor(): void
    {
        $client = new DatabaseQueueClient($this->memoryPdo(), clock: new FakeClock(100));
        $client->ensureSchema();

        $client->enqueue(new JobEntity(SampleProcessorJob::class, ['value' => 'done', 'shouldFail' => false]));
        $client->enqueue(new JobEntity(SampleProcessorJob::class, ['value' => 'boom', 'shouldFail' => true]));

        $processor = (new JobProcessor($client))->setMaxAttempts(0);

        $first = $client->dequeue();
        self::assertInstanceOf(JobEntity::class, $first);
        self::assertTrue($processor->processJob($first));
        self::assertSame(['done'], SampleProcessorJob::$executed);

        $second = $client->dequeue();
        self::assertInstanceOf(JobEntity::class, $second);
        self::assertFalse($processor->processJob($second));

        $failed = $client->failedJobs();
        self::assertCount(1, $failed);
        self::assertSame('boom failure', $failed[0]->error);
    }

    private function memoryPdo(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }
}

final class SampleProcessorJob extends Job
{
    /** @var list<string> */
    public static array $executed = [];

    public function __construct(
        private readonly string $value,
        private readonly bool $shouldFail = false,
    ) {
    }

    public function handle(): string
    {
        if ($this->shouldFail) {
            throw new RuntimeException($this->value . ' failure');
        }

        self::$executed[] = $this->value;

        return $this->value;
    }

    public static function reset(): void
    {
        self::$executed = [];
    }
}
