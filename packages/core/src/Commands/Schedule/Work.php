<?php
declare(strict_types=1);

namespace NeoFramework\Core\Commands\Schedule;

use Ahc\Cli\Input\Command;
use Ahc\Cli\Output\Color;
use NeoFramework\Core\Commands\ExitCode;
use NeoFramework\Core\Scheduler;
use Throwable;

class Work extends Command
{
    public function __construct()
    {
        parent::__construct("schedule:work","Start processing schedule");

        $this->version("2.0");
    }

    public function execute(): int
    {
        $color = new Color;

        try {
            $scheduleFile = \NeoFramework\Core\Support\ProjectRoot::path() . "schedule.php";
            if (!file_exists($scheduleFile)) {
                echo $color->error("Config file not found in " . $scheduleFile) . PHP_EOL;

                return ExitCode::FAILURE;
            }

            require_once $scheduleFile;

            echo $color->info("Schedule Work started") . PHP_EOL;

            Scheduler::work();

            return ExitCode::OK;
        } catch (Throwable $e) {
            echo $color->error($e->getMessage() . PHP_EOL . $e->getTraceAsString());

            return ExitCode::FAILURE;
        }
    }
}
