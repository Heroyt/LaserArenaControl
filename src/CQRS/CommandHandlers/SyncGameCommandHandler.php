<?php

declare(strict_types=1);

namespace App\CQRS\CommandHandlers;

use App\CQRS\Commands\SyncGameCommand;
use App\Game\Application\UnifiedGamesSwitch;
use App\Services\GameSaver;
use App\Services\LaserLiga\Outbox\LaserLigaOutbox;
use App\Services\LaserLiga\StoredGameSender;
use Lsr\CQRS\CommandHandlerInterface;
use Lsr\CQRS\CommandInterface;
use Throwable;

class SyncGameCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private readonly LaserLigaOutbox    $outbox,
        private readonly UnifiedGamesSwitch $unified,
        private readonly StoredGameSender   $sender,
    ) {
    }

    /**
     * @param  SyncGameCommand  $command
     */
    public function handle(CommandInterface $command): bool {
        try {
            if ($this->unified->enabled) {
                return $this->sender->resend($command->game->code);
            }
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
