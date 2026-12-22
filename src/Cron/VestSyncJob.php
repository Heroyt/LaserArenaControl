<?php

declare(strict_types=1);

namespace App\Cron;

use App\Services\LaserLiga\LigaApi;
use Lsr\Logging\Logger;
use Spiral\RoadRunner\Metrics\Metrics;

final readonly class VestSyncJob extends CronJob
{
    public function __construct(
        private LigaApi $api,
        Metrics $metrics,
    ) {
        parent::__construct($metrics);
    }

    protected function metricLabel(): string {
        return 'vest_sync';
    }

    protected function execute(): void {
        $this->metrics->add('cron_job_started', 1, [$this->metricLabel()]);
        if ($this->api->syncVests()) {
            (new Logger(LOG_DIR, 'cron'))->debug('Vest sync successful');
            $this->metrics->add('cron_job_ok', 1, [$this->metricLabel()]);
            return;
        }
        (new Logger(LOG_DIR, 'cron'))->warning('Vest sync failed');
        $this->metrics->add('cron_job_error', 1, [$this->metricLabel()]);
    }
}
