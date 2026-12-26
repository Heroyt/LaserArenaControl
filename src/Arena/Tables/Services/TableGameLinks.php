<?php

declare(strict_types=1);

namespace App\Arena\Tables\Services;

use App\GameModels\Game\Lasermaxx\Evo5\Game as Evo5Game;
use App\GameModels\Game\Lasermaxx\Evo6\Game as Evo6Game;
use Dibi\Exception;
use Lsr\Db\DB;

/**
 * Which table a game was played at, by game code (LAC-30): `table_games` outlives the legacy game tables, whose
 * `id_table` column is still written and read beside it.
 *
 * Until the legacy tables go, their column is the truth: a game saved by the application writes both, and the installer
 * reconciles the links of everything else (games stored before, games deleted since).
 */
final class TableGameLinks
{
    public const string TABLE = 'table_games';

    /** The legacy game tables with an `id_table` column. */
    private const array GAME_TABLES = [Evo5Game::TABLE, Evo6Game::TABLE];

    /**
     * @param int|null $tableId Null when the game was played at no table
     *
     * @throws Exception
     */
    public function link(string $code, ?int $tableId): void {
        if ($tableId === null) {
            DB::delete(self::TABLE, ['[code] = %s', $code]);
            return;
        }
        DB::query(
            'INSERT INTO %n ([code], [id_table]) VALUES (%s, %i) ON DUPLICATE KEY UPDATE [id_table] = VALUES([id_table])',
            self::TABLE,
            $code,
            $tableId,
        );
    }

    /**
     * Make the links say what the legacy columns say. Changes nothing when they already do.
     *
     * A game without a table of its own keeps the link to the table of a copy of it (the same start): `games:migrate`
     * migrates one copy of a game stored twice and links it to the table only the other one has.
     *
     * @throws Exception
     */
    public function reconcile(): void {
        [$evo5, $evo6] = self::GAME_TABLES;
        DB::query(
            'DELETE [l] FROM %n [l]
             WHERE NOT EXISTS (SELECT 1 FROM %n [g] WHERE [g.code] = [l.code] AND [g.id_table] = [l.id_table])
               AND NOT EXISTS (SELECT 1 FROM %n [g] WHERE [g.code] = [l.code] AND [g.id_table] = [l.id_table])
               AND NOT EXISTS (SELECT 1 FROM %n [g] JOIN %n [c] ON [c.start] = [g.start]
                               WHERE [g.code] = [l.code] AND [g.id_table] IS NULL AND [c.id_table] = [l.id_table])
               AND NOT EXISTS (SELECT 1 FROM %n [g] JOIN %n [c] ON [c.start] = [g.start]
                               WHERE [g.code] = [l.code] AND [g.id_table] IS NULL AND [c.id_table] = [l.id_table])',
            self::TABLE,
            $evo5,
            $evo6,
            $evo5,
            $evo5,
            $evo6,
            $evo6,
        );
        foreach (self::GAME_TABLES as $games) {
            DB::query(
                'INSERT INTO %n ([code], [id_table])
                 SELECT [code], [id_table] FROM %n WHERE [id_table] IS NOT NULL AND [code] IS NOT NULL
                 ON DUPLICATE KEY UPDATE [id_table] = VALUES([id_table])',
                self::TABLE,
                $games,
            );
        }
    }
}
