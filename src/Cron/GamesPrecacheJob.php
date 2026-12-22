<?php

declare(strict_types=1);

namespace App\Cron;

use App\Services\ResultsPrecacheService;
use Lsr\Logging\Logger;
use Spiral\RoadRunner\Metrics\Metrics;

final readonly class GamesPrecacheJob extends CronJob
{
    public function __construct(
        private ResultsPrecacheService $precacheService,
        Metrics $metrics,
    ) {
        parent::__construct($metrics);
    }

    protected function metricLabel(): string {
        return 'game_precache';
    }

    protected function execute(): void {
        $this->metrics->add('cron_job_started', 1, [$this->metricLabel()]);
        if ($this->precacheService->precacheNextGame()) {
            (new Logger(LOG_DIR, 'cron'))->debug('Precached game results');
        }
        $this->metrics->add('cron_job_ok', 1, [$this->metricLabel()]);
    }
}
