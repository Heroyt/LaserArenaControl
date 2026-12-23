<?php

declare(strict_types=1);

namespace App\Cron;

use App\Core\Telemetry\Telemetry;
use App\Services\SyncService;
use Spiral\RoadRunner\Metrics\Metrics;

final readonly class GamesSyncJob extends CronJob
{
    public function __construct(
        Metrics       $metrics,
        public int    $limit = 5,
        public ?float $timeout = null,
    ) {
        parent::__construct($metrics);
    }

    protected function metricLabel(): string {
        return 'game_sync';
    }

    protected function execute(): void {
        $this->metrics->add('cron_job_started', 1, [$this->metricLabel()]);
        ob_start();
        SyncService::syncGames($this->limit, $this->timeout);
        Telemetry::logger(LOG_DIR, 'cron')->debug('Games sync done' . PHP_EOL . ob_get_clean());
        $this->metrics->add('cron_job_ok', 1, [$this->metricLabel()]);
    }
}
