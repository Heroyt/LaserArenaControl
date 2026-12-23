<?php

declare(strict_types=1);

namespace App\Cron;

use App\Core\Telemetry\Telemetry;
use App\CQRS\Commands\ClearGroupsCommand;
use App\Game\Infrastructure\DibiLoadSnapshots;
use Lsr\CQRS\CommandBus;
use Spiral\RoadRunner\Metrics\Metrics;

/**
 * Daily housekeeping of what games leave behind: old groups and the settings of old loads.
 */
final readonly class ClearGroupsJob extends CronJob
{
    private const int KEEP_UNPLAYED_LOADS_DAYS = 7;

    public function __construct(
        private CommandBus        $commandBus,
        private DibiLoadSnapshots $loads,
        Metrics                   $metrics,
    ) {
        parent::__construct($metrics);
    }

    protected function metricLabel(): string {
        return 'clear_groups';
    }

    protected function execute(): void {
        $this->metrics->add('cron_job_started', 1, [$this->metricLabel()]);
        $response = $this->commandBus->dispatch(new ClearGroupsCommand());
        $loads = $this->loads->removeUnplayed(self::KEEP_UNPLAYED_LOADS_DAYS);
        Telemetry::logger(LOG_DIR, 'cron')
            ->debug(
                'Cleared old groups',
                ['deleted' => $response->deleted, 'hidden' => $response->hidden, 'unplayedLoads' => $loads],
            );
        $this->metrics->add('cron_job_ok', 1, [$this->metricLabel()]);
    }
}
