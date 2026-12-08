<?php
declare(strict_types=1);

namespace NeoFramework\QueueDatabase;

use Closure;
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Jobs\Interfaces\Client;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use NeoFramework\Core\Support\Id;
use RuntimeException;
use Throwable;

/**
 * Coordenador de lote de jobs com acompanhamento de progresso, cancelamento e callbacks `then`/`catch`/`finally`.
 */
final class JobBatch
{
    private readonly string $id;
    private readonly ClockInterface $clock;
    private bool $allowFailures = false;
    private bool $catchInvoked = false;
    private bool $completionInvoked = false;

    /** @var list<array{job: JobEntity, queue: string}> */
    private array $entries = [];

    /** @var list<Closure(BatchState): void> */
    private array $thenCallbacks = [];

    /** @var list<Closure(BatchState, ?Throwable): void> */
    private array $catchCallbacks = [];

    /** @var list<Closure(BatchState): void> */
    private array $finallyCallbacks = [];

    /**
     * @param list<JobEntity> $jobs
     */
    public function __construct(
        private readonly BatchStoreInterface $store,
        private readonly Client $client,
        private readonly string $name = '',
        array $jobs = [],
        private readonly string $defaultQueue = 'default',
        ?ClockInterface $clock = null,
        ?string $id = null,
    ) {
        $this->id = $id !== null && $id !== '' ? $id : Id::randomHex(16);
        $this->clock = $clock ?? new SystemClock();

        foreach ($jobs as $job) {
            $this->add($job, $this->defaultQueue);
        }
    }

    public function id(): string
    {
        return $this->id;
    }

    public function add(JobEntity $job, ?string $queue = null): self
    {
        $this->entries[] = [
            'job' => $job,
            'queue' => $queue ?? $this->defaultQueue,
        ];

        return $this;
    }

    public function allowFailures(bool $allow = true): self
    {
        $this->allowFailures = $allow;

        return $this;
    }

    /**
     * @param callable(BatchState): void $callback
     */
    public function then(callable $callback): self
    {
        $this->thenCallbacks[] = Closure::fromCallable($callback);

        return $this;
    }

    /**
     * @param callable(BatchState, ?Throwable): void $callback
     */
    public function catch(callable $callback): self
    {
        $this->catchCallbacks[] = Closure::fromCallable($callback);

        return $this;
    }

    /**
     * @param callable(BatchState): void $callback
     */
    public function finally(callable $callback): self
    {
        $this->finallyCallbacks[] = Closure::fromCallable($callback);

        return $this;
    }

    public function dispatch(): BatchState
    {
        $now = $this->clock->now();
        $total = count($this->entries);
        $state = new BatchState(
            id: $this->id,
            name: $this->name,
            totalJobs: $total,
            pendingJobs: $total,
            failedJobs: 0,
            cancelled: false,
            allowFailures: $this->allowFailures,
            createdAt: $now,
            finishedAt: null,
        );

        $this->store->create($state);

        if ($total === 0) {
            return $this->handleCompletionIfFinished($state);
        }

        foreach ($this->entries as $entry) {
            if (!$this->client->enqueue($entry['job'], $entry['queue'])) {
                throw new RuntimeException("Failed to enqueue job '{$entry['job']->getId()}' for batch '{$this->id}'.");
            }
        }

        return $this->store->find($this->id) ?? $state;
    }

    public function reportJobSuccess(): ?BatchState
    {
        $state = $this->store->recordSuccess($this->id);
        if ($state === null) {
            return null;
        }

        return $this->handleCompletionIfFinished($state);
    }

    public function reportJobFailure(?Throwable $exception = null): ?BatchState
    {
        $state = $this->store->recordFailure($this->id);
        if ($state === null) {
            return null;
        }

        if (!$state->allowFailures && !$state->cancelled) {
            $this->store->cancel($this->id);
            $state = $this->store->find($this->id) ?? $state;
        }

        if (!$this->catchInvoked && $state->failedJobs === 1) {
            $this->catchInvoked = true;
            foreach ($this->catchCallbacks as $callback) {
                $callback($state, $exception);
            }
        }

        return $this->handleCompletionIfFinished($state);
    }

    public function cancel(): void
    {
        $this->store->cancel($this->id);
    }

    public function state(): ?BatchState
    {
        return $this->store->find($this->id);
    }

    private function handleCompletionIfFinished(BatchState $state): BatchState
    {
        if ($state->pendingJobs > 0) {
            return $state;
        }

        $alreadyFinished = $state->finishedAt !== null;
        if (!$alreadyFinished) {
            $this->store->markFinished($this->id, $this->clock->now());
            $state = $this->store->find($this->id) ?? $state;
        }

        if (!$alreadyFinished && !$this->completionInvoked) {
            $this->completionInvoked = true;

            if (!$state->hasFailures() && !$state->cancelled) {
                foreach ($this->thenCallbacks as $callback) {
                    $callback($state);
                }
            }

            foreach ($this->finallyCallbacks as $callback) {
                $callback($state);
            }
        }

        return $state;
    }
}
