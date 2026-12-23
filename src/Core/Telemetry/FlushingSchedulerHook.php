<?php

declare(strict_types=1);

namespace App\Core\Telemetry;

use App\Cron\CronJob;
use Lsr\Roadrunner\Lifecycle\WorkerLifecycleHookInterface;
use Lsr\Scheduler\Lifecycle\SchedulerLifecycleHookInterface;
use Lsr\Scheduler\Lifecycle\SchedulerLifecycleScopeInterface;
use OpenTelemetry\API\Trace\Span;
use Throwable;

/**
 * Around the scheduler hook of `lsr/otel`, for the scheduler processes that run for days:
 *  - every job is a trace of its own, not a child of the `scheduler:run` command span,
 *  - nothing else flushes them, so what was recorded is sent after a job, at most as often as `$flush` allows,
 *  - a job that catches its own exception ({@see CronJob}) reports it with {@see self::fail()}, so it counts
 *    as failed (`lsr.scheduler.executions` with `lsr.operation.outcome=failure`).
 */
final class FlushingSchedulerHook implements SchedulerLifecycleHookInterface
{
    /** The job running in this process; a scheduler process runs one job at a time */
    private static ?SchedulerLifecycleScopeInterface $running = null;

    public function __construct(
        private readonly SchedulerLifecycleHookInterface $inner,
        private readonly WorkerLifecycleHookInterface    $flush,
    ) {
    }

    public static function fail(Throwable $exception): void {
        self::$running?->recordException($exception);
    }

    public function begin(string $kind, string $name): SchedulerLifecycleScopeInterface {
        // An invalid span as the parent: the job starts a new trace
        $root = Span::getInvalid()->activate();
        $scope = self::$running = $this->inner->begin($kind, $name);
        return new FlushingSchedulerScope($scope, function () use ($root): void {
            self::$running = null;
            $root->detach();
            // Never throws; gives up after the export timeout when the collector is down
            $this->flush->afterIteration();
        });
    }
}
