<?php

declare(strict_types=1);

namespace App\Core\Workers;

use Override;
use Psr\Log\LoggerInterface;
use Spiral\RoadRunner\Jobs\Task\ReceivedTaskInterface;

class JobsWorker extends \Lsr\Roadrunner\Workers\JobsWorker
{
    private ?LoggerInterface $workerLogger = null;

    #[Override]
    public function setLogger(LoggerInterface $logger): static {
        $this->workerLogger = $logger;
        return parent::setLogger($logger);
    }

    #[Override]
    public function handleTask(ReceivedTaskInterface $task): void {
        SavedSettings::reload($this->workerLogger ?? $this->app->getLogger());
        try {
            parent::handleTask($task);
        } finally {
            OpenTransaction::rollback($this->workerLogger ?? $this->app->getLogger(), 'the job ' . $task->getName());
        }
    }
}
