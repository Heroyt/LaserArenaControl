<?php

declare(strict_types=1);

namespace App\Tasks;

use App\Services\LaserLiga\LigaApi;
use App\Services\LaserLiga\Outbox\LaserLigaOutbox;
use Lsr\ObjectValidation\Exceptions\ValidationException;
use Lsr\Roadrunner\Tasks\TaskDispatcherInterface;
use Lsr\Roadrunner\Tasks\TaskPayloadInterface;
use Spiral\RoadRunner\Jobs\Task\ReceivedTaskInterface;

readonly class MusicSyncTask implements TaskDispatcherInterface
{
    public function __construct(
        private LigaApi         $api,
        private LaserLigaOutbox $outbox,
    ) {
    }

    public static function getDiName(): string {
        return 'task.musicSync';
    }

    public function process(ReceivedTaskInterface $task, ?TaskPayloadInterface $payload = null): void {
        if ($this->outbox->isEnabled()) {
            // Also queued with the change itself; queued again here for the preview made since.
            $this->outbox->enqueueMusic();
            $task->ack();
            return;
        }
        try {
            if ($this->api->syncMusicModes()) {
                $task->ack();
                return;
            }
        } catch (ValidationException $e) {
            $task->nack($e);
            return;
        }
        $task->nack('Error');
    }
}
