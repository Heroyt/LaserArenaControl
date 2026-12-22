<?php

declare(strict_types=1);

namespace App\Cron;

use App\Services\LaserLiga\Outbox\LaserLigaOutbox;
use App\Services\LaserLiga\Outbox\OutboxDelivery;
use Spiral\RoadRunner\Metrics\Metrics;

/**
 * Sends the LaserLiga outbox and reports how much of it still waits (`liga_outbox_undelivered`).
 */
final readonly class LigaOutboxJob extends CronJob
{
    public function __construct(
        Metrics                 $metrics,
        private LaserLigaOutbox $outbox,
        private OutboxDelivery  $delivery,
    ) {
        parent::__construct($metrics);
    }

    protected function metricLabel(): string {
        return 'liga_outbox';
    }

    protected function execute(): void {
        if ( ! $this->outbox->isEnabled()) {
            return;
        }

        $this->metrics->add('cron_job_started', 1, [$this->metricLabel()]);
        $this->delivery->deliver();
        $this->metrics->set('liga_outbox_undelivered', $this->outbox->status()->pending);
        $this->metrics->add('cron_job_ok', 1, [$this->metricLabel()]);
    }
}
