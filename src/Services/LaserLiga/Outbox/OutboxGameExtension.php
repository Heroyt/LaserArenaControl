<?php

declare(strict_types=1);

namespace App\Services\LaserLiga\Outbox;

use App\Core\Extensions\GameDataExtensionInterface;
use App\GameModels\Game\Game;
use App\GameModels\Game\Player;
use App\GameModels\Game\Team;
use App\Services\GameSaver;
use Dibi\Row;

/**
 * Puts a saved game that LaserLiga does not have yet into the outbox. A game data extension is saved inside the
 * transaction of `Game::save()`, before the players of a Lasermaxx game; {@see GameSaver} holds the whole
 * save in one transaction, so the game and its outbox row are written together or not at all.
 */
readonly class OutboxGameExtension implements GameDataExtensionInterface
{
    public function __construct(private LaserLigaOutbox $outbox) {
    }

    /** @param Game<*, *>|Team<*, *>|Player<*, *> $game */
    public function init(Game|Team|Player $game): void {
    }

    /** @param Game<*, *>|Team<*, *>|Player<*, *> $game */
    public function parseRow(Row $row, Game|Team|Player $game): void {
    }

    /**
     * @param array<string, mixed>                 $data
     * @param Game<*, *>|Team<*, *>|Player<*, *>   $game
     */
    public function addQueryData(array &$data, Game|Team|Player $game): void {
    }

    /**
     * @param array<string, mixed>                 $data
     * @param Game<*, *>|Team<*, *>|Player<*, *>   $game
     */
    public function addJsonData(array &$data, Game|Team|Player $game): void {
    }

    /** @param Game<*, *>|Team<*, *>|Player<*, *> $game */
    public function save(Game|Team|Player $game): bool {
        if ($game instanceof Game && ! $game->sync && $this->outbox->isEnabled()) {
            $this->outbox->enqueueGame($game->code);
        }

        return true;
    }
}
