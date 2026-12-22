<?php

declare(strict_types=1);

namespace App\Cron;

use App\Core\Info;
use App\Services\LaserLiga\LigaApi;
use Lsr\Logging\Logger;
use Lsr\Scheduler\SchedulerJobContext;
use Lsr\Scheduler\SchedulerJobInterface;
use Throwable;

/**
 * A scheduled job.
 *
 * The scheduler is one long-lived process that runs the jobs one after another. A job that throws must not stop it
 * (and so the other jobs): the failure is logged and the next job runs on schedule. The state the web workers
 * recycle after a few requests is refreshed before each run, so a setting saved in the meantime is picked up
 * (for example the LaserLiga API key).
 */
abstract readonly class CronJob implements SchedulerJobInterface
{
    final public function run(SchedulerJobContext $context): void {
        try {
            Info::clearStaticCache();
            if (isset(LigaApi::$instance)) {
                LigaApi::$instance->reloadSettings();
            }
            $this->execute();
        } catch (Throwable $e) {
            new Logger(LOG_DIR, 'cron')->exception($e);
        }
    }

    abstract protected function execute(): void;
}
