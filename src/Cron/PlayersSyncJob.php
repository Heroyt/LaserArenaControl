<?php

declare(strict_types=1);

namespace App\Cron;

use App\Services\LaserLiga\PlayerSynchronizationService;
use Lsr\Logging\Logger;
use Spiral\RoadRunner\Metrics\Metrics;

final readonly class PlayersSyncJob extends CronJob
{
    public function __construct(
        private PlayerSynchronizationService $synchronizationService,
        Metrics $metrics,
    ) {
        parent::__construct($metrics);
    }

    protected function metricLabel(): string {
        return 'liga_players_sync';
    }

    protected function execute(): void {
        $this->metrics->add('cron_job_started', 1, [$this->metricLabel()]);
        $this->synchronizationService->syncAllLocalPlayers();
        $this->synchronizationService->syncAllArenaPlayers();
        (new Logger(LOG_DIR, 'cron'))->debug('Liga players sync done');
        $this->metrics->add('cron_job_ok', 1, [$this->metricLabel()]);
    }
}
