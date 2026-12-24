<?php

declare(strict_types=1);

namespace App\Cron;

use App\Agent\Timeline\GameTimelines;
use Spiral\RoadRunner\Metrics\Metrics;

/**
 * Removes the kept live events once their time is over; the timelines of the games stay.
 */
final readonly class LiveEventsCleanupJob extends CronJob
{
    public function __construct(
        private GameTimelines $timelines,
        Metrics               $metrics,
    ) {
        parent::__construct($metrics);
    }

    protected function metricLabel(): string {
        return 'live_events_cleanup';
    }

    protected function execute(): void {
        $this->metrics->add('cron_job_started', 1, [$this->metricLabel()]);
        $this->timelines->cleanUp();
        $this->metrics->add('cron_job_ok', 1, [$this->metricLabel()]);
    }
}
