<?php
declare(strict_types=1);

namespace NeoFramework\Core\Commands\Queue;

use Ahc\Cli\Input\Command;
use Ahc\Cli\Output\Color;
use NeoFramework\Core\Commands\ExitCode;
use NeoFramework\Core\Jobs\QueueManager;
use Throwable;

class Clear extends Command
{
    public function __construct()
    {
        parent::__construct("queue:clear","Clear all of the jobs from the specified queue");

        $this->version("2.0")->arguments('[queue]');
    }

    public function execute(null|string $queue = "default"): int
    {
        $color = new Color;
        $queue = $queue ?: "default";

        try {
            echo $color->ok("Clear " . QueueManager::getInstance()->getClient()->clear($queue) . " jobs from queue " . $queue . PHP_EOL);

            return ExitCode::OK;
        } catch (Throwable $e) {
            echo $color->error($e->getMessage() . PHP_EOL . $e->getTraceAsString());

            return ExitCode::FAILURE;
        }
    }
}
