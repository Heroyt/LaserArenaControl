<?php

declare(strict_types=1);

namespace App\Cron;

use App\Core\Telemetry\Telemetry;
use App\Services\LogFileArchiver;
use Spiral\RoadRunner\Metrics\Metrics;

final readonly class LogArchiveJob extends CronJob
{
    public function __construct(
        private LogFileArchiver $archiver,
        Metrics                 $metrics,
    ) {
        parent::__construct($metrics);
    }

    protected function metricLabel(): string {
        return 'log_archive';
    }

    protected function execute(): void {
        $this->metrics->add('cron_job_started', 1, [$this->metricLabel()]);
        $logger = Telemetry::logger(LOG_DIR, 'cron');
        // The expired request logs go first, so that they are not packed once more
        $errors = [
            ...$this->archiver->removeExpired(LOG_DIR),
            ...$this->archiver->archive(LOG_DIR, LOG_DIR . 'archive/'),
        ];
        foreach ($errors as $error) {
            $logger->warning('Log archive failed, the files were kept: ' . $error);
        }
        $logger->debug('Log archive done');
        if ($errors !== []) {
            $this->reportFailure();
            return;
        }
        $this->metrics->add('cron_job_ok', 1, [$this->metricLabel()]);
    }
}
