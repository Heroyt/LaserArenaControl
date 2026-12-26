<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Lsr\LgDomain\Migration\MappedGame;
use Lsr\LgDomain\Migration\MappedGameStage;

/**
 * A legacy game marked as sent to LaserLiga stays sent. The library takes the time of the import for the time it was
 * sent, which some old games lack; theirs is the end of the game, else its start.
 */
final class SentWithoutImportTime implements MappedGameStage
{
    public function process(MappedGame $mapped): void {
        if ($mapped->game->syncedAt === null && $mapped->legacy->game->bool('sync')) {
            $mapped->game->syncedAt = $mapped->game->end ?? $mapped->game->start;
        }
    }
}
