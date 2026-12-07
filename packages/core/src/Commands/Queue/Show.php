<?php
declare(strict_types=1);

namespace NeoFramework\Core\Commands\Queue;

use Ahc\Cli\Input\Command;
use Ahc\Cli\Output\Color;
use NeoFramework\Core\Commands\ExitCode;
use NeoFramework\Core\Jobs\QueueManager;
use Throwable;

class Show extends Command
{
    public function __construct()
    {
        parent::__construct("queue:show","Show all of the jobs from the specified queue");

        $this->version("2.0")->arguments('[queue] [limit]');
    }

    public function execute(null|string $queue = "default", null|int|string $limit = 15): int
    {
        $color = new Color;
        $queue = $queue ?: "default";
        $resolvedLimit = $limit === null ? 15 : max(1, (int) $limit);

        try {
            $jobs = QueueManager::getInstance()->getClient()->getJobs($queue, $resolvedLimit);
            echo $color->info(json_encode($jobs, JSON_THROW_ON_ERROR) . PHP_EOL);

            return ExitCode::OK;
        } catch (Throwable $e) {
            echo $color->error($e->getMessage() . PHP_EOL . $e->getTraceAsString());

            return ExitCode::FAILURE;
        }
    }
}
