<?php
declare(strict_types=1);

namespace NeoFramework\QueueDatabase;

use Closure;
use NeoFramework\Core\Abstract\Job;
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Jobs\Interfaces\Client;
use RuntimeException;
use Throwable;

/**
 * Encadeamento fluente de etapas de jobs com despacho em fila ou execução síncrona com curto-circuito em falha.
 */
final class JobChain
{
    /** @var list<array{job: JobEntity, queue: string}> */
    private array $steps = [];

    /** @var list<Closure(Throwable, JobEntity, int): void> */
    private array $failureHandlers = [];

    /**
     * @param list<JobEntity> $jobs
     */
    public function __construct(
        array $jobs = [],
        string $defaultQueue = 'default',
    ) {
        foreach ($jobs as $job) {
            $this->add($job, $defaultQueue);
        }
    }

    public function add(JobEntity $job, string $queue = 'default'): self
    {
        $this->steps[] = ['job' => $job, 'queue' => $queue];

        return $this;
    }

    /**
     * @param callable(Throwable, JobEntity, int): void $onFailure
     */
    public function catch(callable $onFailure): self
    {
        $this->failureHandlers[] = Closure::fromCallable($onFailure);

        return $this;
    }

    /**
     * @return list<array{job: JobEntity, queue: string}>
     */
    public function steps(): array
    {
        return $this->steps;
    }

    public function dispatch(Client $client): bool
    {
        foreach ($this->steps as $index => $step) {
            try {
                if (!$client->enqueue($step['job'], $step['queue'])) {
                    $this->notifyFailure(
                        new RuntimeException("Failed to enqueue chain step {$index} ({$step['job']->getClass()})."),
                        $step['job'],
                        $index,
                    );

                    return false;
                }
            } catch (Throwable $e) {
                $this->notifyFailure($e, $step['job'], $index);

                return false;
            }
        }

        return true;
    }

    /**
     * Executa as etapas em sequência; interrompe imediatamente e aciona `catch` na primeira falha.
     *
     * @param (callable(JobEntity, string, int): mixed)|null $runner
     */
    public function runSynchronously(?callable $runner = null): bool
    {
        foreach ($this->steps as $index => $step) {
            $job = $step['job'];
            $queue = $step['queue'];

            try {
                $outcome = $runner !== null
                    ? $runner($job, $queue, $index)
                    : $this->executeJobEntity($job);

                if ($outcome === false) {
                    throw new RuntimeException("Chain step {$index} ({$job->getClass()}) failed.");
                }
            } catch (Throwable $e) {
                $this->notifyFailure($e, $job, $index);

                return false;
            }
        }

        return true;
    }

    private function executeJobEntity(JobEntity $job): mixed
    {
        $class = $job->getClass();
        if (!class_exists($class) || !is_subclass_of($class, Job::class)) {
            throw new RuntimeException("Job class '{$class}' must extend " . Job::class . '.');
        }

        $instance = new $class(...$job->getArgs());

        return $instance->handle();
    }

    private function notifyFailure(Throwable $exception, JobEntity $job, int $stepIndex): void
    {
        foreach ($this->failureHandlers as $handler) {
            $handler($exception, $job, $stepIndex);
        }
    }
}
