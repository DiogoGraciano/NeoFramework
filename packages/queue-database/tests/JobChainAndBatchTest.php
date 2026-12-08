<?php
declare(strict_types=1);

namespace NeoFramework\QueueDatabase\Tests;

use InvalidArgumentException;
use NeoFramework\Core\Abstract\Job;
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Jobs\Interfaces\Client;
use NeoFramework\Core\Testing\FakeClock;
use NeoFramework\Core\Testing\FakeQueue;
use NeoFramework\QueueDatabase\BackoffStrategy;
use NeoFramework\QueueDatabase\BatchState;
use NeoFramework\QueueDatabase\BatchStoreInterface;
use NeoFramework\QueueDatabase\DatabaseQueueClient;
use NeoFramework\QueueDatabase\JobBatch;
use NeoFramework\QueueDatabase\JobChain;
use NeoFramework\QueueDatabase\Stores\InMemoryBatchStore;
use NeoFramework\QueueDatabase\Stores\PdoBatchStore;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class JobChainAndBatchTest extends TestCase
{
    private ?string $sqliteFile = null;

    protected function setUp(): void
    {
        parent::setUp();
        ChainRecorder::reset();
    }

    protected function tearDown(): void
    {
        if ($this->sqliteFile !== null && is_file($this->sqliteFile)) {
            @unlink($this->sqliteFile);
        }
        ChainRecorder::reset();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{BackoffStrategy, int, int}>
     */
    public static function backoffProvider(): iterable
    {
        yield 'fixed attempt 1' => [BackoffStrategy::fixed(10), 1, 10];
        yield 'fixed attempt 4' => [BackoffStrategy::fixed(10), 4, 10];
        yield 'linear attempt 1' => [BackoffStrategy::linear(5), 1, 5];
        yield 'linear attempt 3' => [BackoffStrategy::linear(5), 3, 15];
        yield 'linear capped' => [BackoffStrategy::linear(5, maxSeconds: 12), 4, 12];
        yield 'exponential attempt 1' => [BackoffStrategy::exponential(5, 2.0), 1, 5];
        yield 'exponential attempt 2' => [BackoffStrategy::exponential(5, 2.0), 2, 10];
        yield 'exponential attempt 3' => [BackoffStrategy::exponential(5, 2.0), 3, 20];
        yield 'exponential capped' => [BackoffStrategy::exponential(5, 2.0, maxSeconds: 15), 3, 15];
        yield 'attempt zero clamps to 1' => [BackoffStrategy::exponential(5, 2.0), 0, 5];
        yield 'overflow protection with max' => [BackoffStrategy::exponential(5, 2.0, maxSeconds: 60), 5000, 60];
    }

    #[DataProvider('backoffProvider')]
    public function testBackoffStrategyCalculatesExpectedDelays(BackoffStrategy $strategy, int $attempt, int $expected): void
    {
        self::assertSame($expected, $strategy->delayForAttempt($attempt));
    }

    public function testBackoffStrategyRejectsInvalidConfiguration(): void
    {
        foreach ([
            static fn (): BackoffStrategy => new BackoffStrategy('random', 5),
            static fn (): BackoffStrategy => new BackoffStrategy(BackoffStrategy::STRATEGY_FIXED, -1),
            static fn (): BackoffStrategy => new BackoffStrategy(BackoffStrategy::STRATEGY_EXPONENTIAL, 5, 0.5),
            static fn (): BackoffStrategy => new BackoffStrategy(BackoffStrategy::STRATEGY_LINEAR, 5, 2.0, -10),
        ] as $factory) {
            try {
                $factory();
                self::fail('Expected InvalidArgumentException for invalid BackoffStrategy config.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testJobChainDispatchesStepsInOrderAndHandlesEnqueueFailure(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $client = new DatabaseQueueClient($pdo, clock: new FakeClock(100));
        $client->ensureSchema();

        $step1 = new JobEntity(ChainSuccessJob::class, ['label' => 'one']);
        $step2 = new JobEntity(ChainSuccessJob::class, ['label' => 'two']);
        $step3 = new JobEntity(ChainSuccessJob::class, ['label' => 'three']);

        $chain = (new JobChain())
            ->add($step1)
            ->add($step2, 'emails')
            ->add($step3);

        self::assertCount(3, $chain->steps());
        self::assertTrue($chain->dispatch($client));

        self::assertSame(2, $client->size('default'));
        self::assertSame(1, $client->size('emails'));
        self::assertSame($step1->getId(), $client->dequeue('default')?->getId());
        self::assertSame($step3->getId(), $client->dequeue('default')?->getId());
        self::assertSame($step2->getId(), $client->dequeue('emails')?->getId());

        $failingClient = $this->createStub(Client::class);
        $failingClient->method('enqueue')->willReturn(false);

        $caught = [];
        $failedChain = (new JobChain([$step1]))->catch(static function (Throwable $e, JobEntity $job, int $index) use (&$caught): void {
            $caught[] = [$e->getMessage(), $job->getId(), $index];
        });

        self::assertFalse($failedChain->dispatch($failingClient));
        self::assertCount(1, $caught);
        self::assertSame($step1->getId(), $caught[0][1]);
        self::assertSame(0, $caught[0][2]);
    }

    public function testJobChainRunSynchronouslyExecutesAllStepsAndShortCircuitsOnThrowOrFalse(): void
    {
        $catchCalled = false;
        $successChain = (new JobChain())
            ->add(new JobEntity(ChainSuccessJob::class, ['label' => 'first']))
            ->add(new JobEntity(ChainSuccessJob::class, ['label' => 'second']))
            ->catch(static function () use (&$catchCalled): void {
                $catchCalled = true;
            });

        self::assertTrue($successChain->runSynchronously());
        self::assertFalse($catchCalled);
        self::assertSame(['first', 'second'], ChainRecorder::$log);

        ChainRecorder::reset();

        $failures = [];
        $failingChain = (new JobChain())
            ->add(new JobEntity(ChainSuccessJob::class, ['label' => 'step-0']))
            ->add(new JobEntity(ChainThrowingJob::class, ['message' => 'step 1 exploded']))
            ->add(new JobEntity(ChainSuccessJob::class, ['label' => 'step-2-never-runs']))
            ->catch(static function (Throwable $e, JobEntity $job, int $index) use (&$failures): void {
                $failures[] = ['message' => $e->getMessage(), 'class' => $job->getClass(), 'index' => $index];
            });

        self::assertFalse($failingChain->runSynchronously());
        self::assertSame(['step-0'], ChainRecorder::$log);
        self::assertCount(1, $failures);
        self::assertSame('step 1 exploded', $failures[0]['message']);
        self::assertSame(ChainThrowingJob::class, $failures[0]['class']);
        self::assertSame(1, $failures[0]['index']);

        // Custom runner returning false also triggers catch and skips subsequent steps.
        $executed = [];
        $runnerFailures = [];
        $customChain = (new JobChain())
            ->add(new JobEntity(ChainSuccessJob::class, ['label' => 'a']))
            ->add(new JobEntity(ChainSuccessJob::class, ['label' => 'b']))
            ->add(new JobEntity(ChainSuccessJob::class, ['label' => 'c']))
            ->catch(static function (Throwable $e, JobEntity $job, int $index) use (&$runnerFailures): void {
                $runnerFailures[] = [$e->getMessage(), $index];
            });

        $result = $customChain->runSynchronously(static function (JobEntity $job, string $queue, int $index) use (&$executed): bool {
            $executed[] = $job->getArgs()['label'] ?? '';

            return $index !== 1;
        });

        self::assertFalse($result);
        self::assertSame(['a', 'b'], $executed);
        self::assertCount(1, $runnerFailures);
        self::assertSame(1, $runnerFailures[0][1]);

        $invalidJobCatch = null;
        $invalidChain = (new JobChain())
            ->add(new JobEntity('NonExistent\\JobClass'))
            ->catch(static function (Throwable $e) use (&$invalidJobCatch): void {
                $invalidJobCatch = $e->getMessage();
            });
        self::assertFalse($invalidChain->runSynchronously());
        self::assertIsString($invalidJobCatch);
        self::assertStringContainsString('must extend', $invalidJobCatch);
    }

    /**
     * @return iterable<string, array{callable(): BatchStoreInterface}>
     */
    public static function batchStoreProvider(): iterable
    {
        yield 'in-memory' => [static fn (): BatchStoreInterface => new InMemoryBatchStore()];
        yield 'pdo-sqlite' => [static function (): BatchStoreInterface {
            $pdo = new PDO('sqlite::memory:');
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $store = new PdoBatchStore($pdo);
            $store->ensureSchema();

            return $store;
        }];
    }

    /**
     * @param callable(): BatchStoreInterface $storeFactory
     */
    #[DataProvider('batchStoreProvider')]
    public function testJobBatchSuccessLifecycleAndProgress(callable $storeFactory): void
    {
        $store = $storeFactory();
        $queue = new FakeQueue();
        $clock = new FakeClock(1_000);

        $thenStates = [];
        $catchCalls = 0;
        $finallyStates = [];

        $batch = (new JobBatch($store, $queue, 'daily-export', clock: $clock))
            ->add(new JobEntity(ChainSuccessJob::class, ['label' => 'j1']))
            ->add(new JobEntity(ChainSuccessJob::class, ['label' => 'j2']), 'exports')
            ->then(static function (BatchState $state) use (&$thenStates): void {
                $thenStates[] = $state;
            })
            ->catch(static function () use (&$catchCalls): void {
                $catchCalls++;
            })
            ->finally(static function (BatchState $state) use (&$finallyStates): void {
                $finallyStates[] = $state;
            });

        $initial = $batch->dispatch();
        self::assertSame('daily-export', $initial->name);
        self::assertSame(2, $initial->totalJobs);
        self::assertSame(2, $initial->pendingJobs);
        self::assertSame(0, $initial->failedJobs);
        self::assertSame(0.0, $initial->progress());
        self::assertFalse($initial->finished());
        self::assertFalse($initial->hasFailures());
        self::assertSame(1, $queue->size('default'));
        self::assertSame(1, $queue->size('exports'));

        $clock->advance(10);
        $mid = $batch->reportJobSuccess();
        self::assertNotNull($mid);
        self::assertSame(1, $mid->pendingJobs);
        self::assertSame(50.0, $mid->progress());
        self::assertFalse($mid->finished());
        self::assertCount(0, $thenStates);
        self::assertCount(0, $finallyStates);

        $clock->advance(15);
        $done = $batch->reportJobSuccess();
        self::assertNotNull($done);
        self::assertSame(0, $done->pendingJobs);
        self::assertSame(100.0, $done->progress());
        self::assertTrue($done->finished());
        self::assertSame(1_025, $done->finishedAt);
        self::assertFalse($done->hasFailures());
        self::assertCount(1, $thenStates);
        self::assertCount(1, $finallyStates);
        self::assertSame(0, $catchCalls);
    }

    /**
     * @param callable(): BatchStoreInterface $storeFactory
     */
    #[DataProvider('batchStoreProvider')]
    public function testJobBatchFailureCancelsWhenAllowFailuresIsFalse(callable $storeFactory): void
    {
        $store = $storeFactory();
        $queue = new FakeQueue();
        $clock = new FakeClock(2_000);

        $thenCalled = false;
        $caught = [];
        $finallyCalls = 0;

        $batch = (new JobBatch($store, $queue, 'strict-batch', [
            new JobEntity(ChainSuccessJob::class, ['label' => '1']),
            new JobEntity(ChainSuccessJob::class, ['label' => '2']),
        ], clock: $clock))
            ->allowFailures(false)
            ->then(static function () use (&$thenCalled): void {
                $thenCalled = true;
            })
            ->catch(static function (BatchState $state, ?Throwable $e) use (&$caught): void {
                $caught[] = ['failedJobs' => $state->failedJobs, 'cancelled' => $state->cancelled, 'error' => $e?->getMessage()];
            })
            ->finally(static function () use (&$finallyCalls): void {
                $finallyCalls++;
            });

        $batch->dispatch();
        $afterFailure = $batch->reportJobFailure(new RuntimeException('boom-1'));

        self::assertNotNull($afterFailure);
        self::assertTrue($afterFailure->cancelled);
        self::assertTrue($afterFailure->hasFailures());
        self::assertSame(1, $afterFailure->failedJobs);
        self::assertSame(1, $afterFailure->pendingJobs);
        self::assertFalse($afterFailure->finished());
        self::assertCount(1, $caught);
        self::assertSame('boom-1', $caught[0]['error']);
        self::assertTrue($caught[0]['cancelled']);

        $afterSecond = $batch->reportJobSuccess();
        self::assertNotNull($afterSecond);
        self::assertTrue($afterSecond->finished());
        self::assertFalse($thenCalled);
        self::assertSame(1, $finallyCalls);
    }

    /**
     * @param callable(): BatchStoreInterface $storeFactory
     */
    #[DataProvider('batchStoreProvider')]
    public function testJobBatchAllowFailuresTrueDoesNotCancelAndStillRunsCatchAndFinally(callable $storeFactory): void
    {
        $store = $storeFactory();
        $queue = new FakeQueue();
        $clock = new FakeClock(3_000);

        $thenCalled = false;
        $catchCount = 0;
        $finallyCount = 0;

        $batch = (new JobBatch($store, $queue, 'tolerant-batch', [
            new JobEntity(ChainSuccessJob::class, ['label' => '1']),
            new JobEntity(ChainSuccessJob::class, ['label' => '2']),
            new JobEntity(ChainSuccessJob::class, ['label' => '3']),
        ], clock: $clock))
            ->allowFailures(true)
            ->then(static function () use (&$thenCalled): void {
                $thenCalled = true;
            })
            ->catch(static function () use (&$catchCount): void {
                $catchCount++;
            })
            ->finally(static function () use (&$finallyCount): void {
                $finallyCount++;
            });

        $batch->dispatch();
        $batch->reportJobFailure(new RuntimeException('err-1'));
        $batch->reportJobFailure(new RuntimeException('err-2'));
        $final = $batch->reportJobSuccess();

        self::assertNotNull($final);
        self::assertFalse($final->cancelled);
        self::assertTrue($final->hasFailures());
        self::assertSame(2, $final->failedJobs);
        self::assertSame(0, $final->pendingJobs);
        self::assertTrue($final->finished());
        self::assertFalse($thenCalled);
        self::assertSame(1, $catchCount);
        self::assertSame(1, $finallyCount);
    }

    /**
     * @param callable(): BatchStoreInterface $storeFactory
     */
    #[DataProvider('batchStoreProvider')]
    public function testJobBatchExplicitCancelAndEmptyBatch(callable $storeFactory): void
    {
        $store = $storeFactory();
        $queue = new FakeQueue();
        $clock = new FakeClock(4_000);

        $thenCalled = false;
        $finallyCalled = false;
        $batch = (new JobBatch($store, $queue, 'manual-cancel', [
            new JobEntity(ChainSuccessJob::class, ['label' => '1']),
        ], clock: $clock))
            ->then(static function () use (&$thenCalled): void {
                $thenCalled = true;
            })
            ->finally(static function () use (&$finallyCalled): void {
                $finallyCalled = true;
            });

        $batch->dispatch();
        $batch->cancel();
        self::assertTrue($batch->state()?->cancelled);

        $done = $batch->reportJobSuccess();
        self::assertTrue($done?->finished());
        self::assertFalse($thenCalled);
        self::assertTrue($finallyCalled);

        // Empty batch finishes immediately on dispatch.
        $emptyThen = false;
        $emptyFinally = false;
        $emptyBatch = (new JobBatch($store, $queue, 'empty', clock: $clock))
            ->then(static function () use (&$emptyThen): void {
                $emptyThen = true;
            })
            ->finally(static function () use (&$emptyFinally): void {
                $emptyFinally = true;
            });

        $emptyState = $emptyBatch->dispatch();
        self::assertTrue($emptyState->finished());
        self::assertSame(100.0, $emptyState->progress());
        self::assertTrue($emptyThen);
        self::assertTrue($emptyFinally);
    }

    public function testPdoBatchStoreGeneratesPortableDdlAndCoordinatesAcrossConnections(): void
    {
        self::assertStringContainsString('TINYINT(1)', PdoBatchStore::schemaStatements('mysql')[0]);
        self::assertStringContainsString('BOOLEAN', PdoBatchStore::schemaStatements('pgsql')[0]);
        self::assertStringContainsString('INTEGER', PdoBatchStore::schemaStatements('sqlite')[0]);

        $this->sqliteFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'neoframework-batch-' . bin2hex(random_bytes(6)) . '.sqlite';
        $pdoA = new PDO('sqlite:' . $this->sqliteFile);
        $pdoA->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdoB = new PDO('sqlite:' . $this->sqliteFile);
        $pdoB->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $storeA = new PdoBatchStore($pdoA);
        $storeB = new PdoBatchStore($pdoB);
        $storeA->ensureSchema();

        $storeA->create(new BatchState(
            id: 'batch-shared',
            name: 'shared',
            totalJobs: 2,
            pendingJobs: 2,
            failedJobs: 0,
            cancelled: false,
            allowFailures: true,
            createdAt: 100,
        ));

        $afterA = $storeA->recordSuccess('batch-shared');
        $afterB = $storeB->recordFailure('batch-shared');

        self::assertSame(1, $afterA?->pendingJobs);
        self::assertSame(0, $afterB?->pendingJobs);
        self::assertSame(1, $afterB?->failedJobs);

        $storeA->markFinished('batch-shared', 250);
        self::assertSame(250, $storeB->find('batch-shared')?->finishedAt);
        self::assertNull($storeA->find('unknown-batch'));
        self::assertNull($storeA->recordSuccess('unknown-batch'));
        self::assertNull($storeA->recordFailure('unknown-batch'));
    }

    public function testPdoBatchStoreRejectsUnsupportedDriverAndInvalidTable(): void
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('getAttribute')->willReturn('sqlsrv');

        try {
            new PdoBatchStore($pdo);
            self::fail('Expected InvalidArgumentException for unsupported driver.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $sqlite = new PDO('sqlite::memory:');
        $this->expectException(InvalidArgumentException::class);
        new PdoBatchStore($sqlite, 'invalid-table!');
    }
}

final class ChainRecorder
{
    /** @var list<string> */
    public static array $log = [];

    public static function reset(): void
    {
        self::$log = [];
    }
}

final class ChainSuccessJob extends Job
{
    public function __construct(
        private readonly string $label,
    ) {
    }

    public function handle(): void
    {
        ChainRecorder::$log[] = $this->label;
    }
}

final class ChainThrowingJob extends Job
{
    public function __construct(
        private readonly string $message,
    ) {
    }

    public function handle(): never
    {
        throw new RuntimeException($this->message);
    }
}
