<?php

declare(strict_types=1);

namespace App\Cron;

use App\CQRS\Commands\ClearGroupsCommand;
use Lsr\CQRS\CommandBus;
use Lsr\Logging\Logger;
use Spiral\RoadRunner\Metrics\Metrics;

final readonly class ClearGroupsJob extends CronJob
{
    public function __construct(
        private CommandBus $commandBus,
        Metrics $metrics,
    ) {
        parent::__construct($metrics);
    }

    protected function metricLabel(): string {
        return 'clear_groups';
    }

    protected function execute(): void {
        $this->metrics->add('cron_job_started', 1, [$this->metricLabel()]);
        $response = $this->commandBus->dispatch(new ClearGroupsCommand());
        new Logger(LOG_DIR, 'cron')
            ->debug(
                'Cleared old groups',
                ['deleted' => $response->deleted, 'hidden' => $response->hidden],
            );
        $this->metrics->add('cron_job_ok', 1, [$this->metricLabel()]);
    }
}
