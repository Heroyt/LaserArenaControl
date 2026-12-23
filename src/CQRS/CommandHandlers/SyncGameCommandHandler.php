<?php

declare(strict_types=1);

namespace App\CQRS\CommandHandlers;

use App\CQRS\Commands\SyncGameCommand;
use App\Services\GameSaver;
use App\Services\LaserLiga\Outbox\LaserLigaOutbox;
use Lsr\CQRS\CommandHandlerInterface;
use Lsr\CQRS\CommandInterface;
use Throwable;

class SyncGameCommandHandler implements CommandHandlerInterface
{
    public function __construct(private readonly LaserLigaOutbox $outbox) {
    }

    /**
     * @param  SyncGameCommand  $command
     */
    public function handle(CommandInterface $command): bool {
        try {
            $command->game->fetch(true);

            // If the sync fails, this will make sure that the game is synced again by cron job. With the outbox on,
            // this save queues the game.
            $command->game->sync = false;
            $saved = GameSaver::save($command->game);

            return $this->outbox->isEnabled() ? $saved : $command->game->sync();
        } catch (Throwable) {
            return false;
        }
    }
}
