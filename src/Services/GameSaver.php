<?php

declare(strict_types=1);

namespace App\Services;

use App\GameModels\Game\Game;
use App\Models\GameGroup;
use Closure;
use Dibi\Row;
use Lsr\Db\DB;
use Throwable;

/**
 * Saves a game whole: its row, teams, players and hits commit together, with what the game data extensions write (the
 * LaserLiga outbox row) and a new group of the game. The own `save()` of a Lasermaxx game commits the game before its
 * players, so save games only through here: what is read from another connection is then never a part of a game
 * (LAC-16).
 */
final class GameSaver
{
    private static int $saving = 0;

    /** Whether a game is being saved through {@see save()}, so what it writes commits with the whole game. */
    public static function isSaving(): bool {
        return self::$saving > 0;
    }

    /**
     * Run a write of a whole game in one transaction, so that what the game data extensions write commits with it.
     *
     * @template T
     * @param Closure(): T $write
     *
     * @return T
     * @throws Throwable When it failed; then nothing of it is stored
     */
    public static function whole(Closure $write): mixed {
        $db = DB::getConnection();
        $db->begin();
        self::$saving++;
        try {
            $result = $write();
            $db->commit();
        } catch (Throwable $e) {
            $db->rollback();
            throw $e;
        } finally {
            self::$saving--;
        }

        return $result;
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
                return $saved = self::saveNewGroup($game) && $game->save();
            });
        } finally {
            self::$saving--;
            // A process that read the game while the transaction was open may have cached the old one.
            $game->clearCache();
        }

        return $saved;
    }

    /**
     * A result file that asks for a new group (`new`, or a group deleted meanwhile) parses into a group that is not
     * stored yet, every time. `Game::save()` writes such a group only after the game row, which then points at no group:
     * store it first. A game that is stored already keeps the group it has, or none, instead.
     *
     * Of two imports of a game at once, one inserts its row; the other fails on the unique start, with its group.
     *
     * @param Game<*, *> $game
     *
     * @return bool Whether the game can be saved
     *
     * @throws Throwable
     */
    private static function saveNewGroup(Game $game): bool {
        // Not getGroup(): it would load the group again for a game that is being taken out of it.
        $group = $game->group;
        if ( ! $group instanceof GameGroup || $group->id !== null || $game->start === null) {
            return true;
        }

        // The row Game::save() will write into.
        /** @var Row|null $stored */
        $stored = DB::select($game::TABLE, '[id_group]')
            ->where(
                'start = %dt OR start = %dt',
                $game->start,
                $game->start->getTimestamp() + ($game->timing->before ?? 20),
            )
            ->fetch(cache: false);

        if ($stored === null) {
            return $group->save();
        }

        $game->group = $stored->id_group === null ? null : GameGroup::get((int) $stored->id_group);

        return true;
    }
}
