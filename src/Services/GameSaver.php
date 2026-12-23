<?php

declare(strict_types=1);

namespace App\Services;

use App\GameModels\Game\Game;
use Lsr\Db\DB;
use Throwable;

/**
 * Saves a game whole: its row, teams, players and hits commit together, with what the game data extensions write (the
 * LaserLiga outbox row). The own `save()` of a Lasermaxx game commits the game before its players, so save games only
 * through here: what is read from another connection is then never a part of a game (LAC-16).
 */
final class GameSaver
{
    private static int $saving = 0;

    /** Whether a game is being saved through {@see save()}, so what it writes commits with the whole game. */
    public static function isSaving(): bool {
        return self::$saving > 0;
    }

    /**
     * @param Game<*, *> $game
     *
     * @return bool Whether it was saved; if not, nothing of it is
     *
     * @throws Throwable
     */
    public static function save(Game $game): bool {
        $saved = false;
        self::$saving++;
        try {
            DB::getConnection()->transaction(static function () use ($game, &$saved): bool {
                return $saved = $game->save();
            });
        } finally {
            self::$saving--;
            // A process that read the game while the transaction was open may have cached the old one.
            $game->clearCache();
        }

        return $saved;
    }
}
