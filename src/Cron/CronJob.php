<?php

declare(strict_types=1);

namespace App\Cron;

use App\Core\Info;
use App\Core\Telemetry\FlushingSchedulerHook;
use App\Core\Telemetry\Telemetry;
use App\Core\Workers\OpenTransaction;
use App\DataObjects\Theme;
use App\Services\LaserLiga\LigaApi;
use Lsr\Scheduler\SchedulerJobContext;
use Lsr\Scheduler\SchedulerJobInterface;
use RuntimeException;
use Spiral\RoadRunner\Metrics\Metrics;
use Throwable;

/**
 * A scheduled job.
 *
 * The scheduler is one long-lived process that runs the jobs one after another. A job that throws must not stop it
 * (and so the other jobs): the failure is logged and the next job runs on schedule. The state the web workers
 * recycle after a few requests is refreshed before each run, so a setting saved in the meantime is picked up
 * (for example the LaserLiga API key). The swallowed failure is counted in `cron_job_error`.
 */
abstract readonly class CronJob implements SchedulerJobInterface
{
    public function __construct(protected Metrics $metrics) {
    }

    final public function run(SchedulerJobContext $context): void {
        // A transaction the caller holds open is left to the caller.
        $callers = OpenTransaction::exists();
        try {
            Info::clearStaticCache();
            Theme::clearStaticCache();
            if (isset(LigaApi::$instance)) {
                LigaApi::$instance->reloadSettings();
            }
            $this->execute();
        } catch (Throwable $e) {
            $logger = Telemetry::logger(LOG_DIR, 'cron');
            $logger->exception($e);
            try {
                $this->reportFailure($e);
            } catch (Throwable $metricsError) {
                // Counting the failure must not stop the scheduler either.
                $logger->exception($metricsError);
            }
        } finally {
            if ( ! $callers) {
                OpenTransaction::rollback(
                    Telemetry::logger(LOG_DIR, 'cron'),
                    'the scheduled job ' . $this->metricLabel(),
                );
            }
        }
    }

    /** A failed run, or part of one: counted in `cron_job_error` and as a failed execution in telemetry */
    protected function reportFailure(?Throwable $exception = null): void {
        FlushingSchedulerHook::fail($exception ?? new RuntimeException('The scheduled job reported a failure.'));
        $this->metrics->add('cron_job_error', 1, [$this->metricLabel()]);
    }

    /**
     * The `job` label of the `cron_job_*` metrics.
     *
     * @return non-empty-string
     */
    abstract protected function metricLabel(): string;

    abstract protected function execute(): void;
}
