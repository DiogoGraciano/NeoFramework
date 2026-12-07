<?php
declare(strict_types=1);

namespace NeoFramework\RoadRunner;

use NeoFramework\Core\Application;

/** Executa o Application sem permitir que uma falha encerre o processo filho. */
final class RoadRunnerWorker
{
    public function __construct(private readonly SessionBridge $sessions = new SessionBridge())
    {
    }

    public function run(Application $application, RoadRunnerHttpWorkerInterface $worker, int $maxRequests = 0, int $gcEvery = 100): void
    {
        if ($maxRequests < 0) throw new \InvalidArgumentException('maxRequests cannot be negative.');
        if ($gcEvery < 1) throw new \InvalidArgumentException('gcEvery must be positive.');

        $consecutiveWaitErrors = 0;

        for ($handled = 0; $maxRequests === 0 || $handled < $maxRequests;) {
            try {
                $request = $worker->waitRequest();
                $consecutiveWaitErrors = 0;
            } catch (\Throwable $error) {
                $this->report($worker, $error);
                if (++$consecutiveWaitErrors >= 10) {
                    break;
                }
                continue;
            }

            if ($request === null) break;
            $response = null;

            try {
                // A sessão abre antes do handle e fecha depois: o RoadRunner não
                // recompõe `$_COOKIE` nem coleta o `Set-Cookie` de `header()`.
                $this->sessions->open($request);
                $response = $this->sessions->close($application->handle($request));
                $worker->respond($response);
            } catch (\Throwable $error) {
                $this->report($worker, $error);
            } finally {
                // Mesmo numa falha a sessão precisa ser fechada e zerada, ou o
                // próximo request herda o id de quem estourou.
                $this->sessions->cleanup();
                $response?->getBody()->close();
                if ((($handled + 1) % $gcEvery) === 0) {
                    gc_collect_cycles();
                }
            }

            $handled++;
        }

        if ($maxRequests !== 0 && $handled >= $maxRequests) $worker->stop();
    }

    private function report(RoadRunnerHttpWorkerInterface $worker, \Throwable $error): void
    {
        try {
            $worker->report($error);
        } catch (\Throwable $reportingError) {
            error_log('NeoFramework RoadRunner worker could not report an error: ' . $reportingError->getMessage());
        }
    }
}
