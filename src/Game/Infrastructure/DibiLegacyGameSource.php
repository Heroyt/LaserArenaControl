<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Closure;
use Dibi\Exception;
use Lsr\Db\Connection;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\Legacy\LegacyGame;
use Lsr\LgDomain\Migration\Legacy\LegacyGameSource;
use Lsr\LgDomain\Migration\Legacy\LegacyRow;
use Throwable;

/**
 * The games of LAC's legacy per-system tables (`evo5_games`, `evo5_teams`, `evo5_players`, `evo5_hits`, the same for
 * EVO-6), for the migration into the unified schema. A batch is read with four queries in one transaction, so a game
 * imported again meanwhile is never read half old, half new.
 */
final readonly class DibiLegacyGameSource implements LegacyGameSource
{
    public function __construct(private Connection $db) {
    }

    /**
     * @return list<LegacyGame>
     * @throws Throwable
     */
    public function gamesAfter(System $system, int $afterLegacyId, int $limit): array {
        return $this->consistently(fn (): array => $this->assemble($system, QueryRows::fetch(
            $this->db,
            'SELECT * FROM %n WHERE [id_game] > %i ORDER BY [id_game] LIMIT %i',
            $system->value . '_games',
            $afterLegacyId,
            max(1, $limit),
        )));
    }

    /**
     * @return list<int>
     * @throws Exception
     */
    public function gameIds(System $system, int $afterLegacyId, int $limit): array {
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [id_game] FROM %n WHERE [id_game] > %i ORDER BY [id_game] LIMIT %i',
            $system->value . '_games',
            $afterLegacyId,
            max(1, $limit),
        );

        return array_map(static fn (LegacyRow $row): int => $row->int('id_game'), $rows);
    }

    /**
     * @param list<int> $legacyIds
     *
     * @return list<LegacyGame>
     * @throws Throwable
     */
    public function games(System $system, array $legacyIds): array {
        if ($legacyIds === []) {
            return [];
        }

        return $this->consistently(fn (): array => $this->assemble($system, QueryRows::fetch(
            $this->db,
            'SELECT * FROM %n WHERE [id_game] IN %in ORDER BY [id_game]',
            $system->value . '_games',
            $legacyIds,
        )));
    }

    public function highestLegacyId(System $system): ?int {
        $id = $this->db->query('SELECT MAX([id_game]) FROM %n', $system->value . '_games')->fetchSingle();

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * @param Closure(): list<LegacyGame> $read
     *
     * @return list<LegacyGame>
     * @throws Throwable
     */
    private function consistently(Closure $read): array {
        $games = [];
        $this->db->transaction(static function () use ($read, &$games): bool {
            $games = $read();
            return true;
        });

        return $games;
    }

    /**
     * @param list<LegacyRow> $games
     *
     * @return list<LegacyGame>
     * @throws Exception
     */
    private function assemble(System $system, array $games): array {
        if ($games === []) {
            return [];
        }
        $ids = array_map(static fn (LegacyRow $game): int => $game->int('id_game'), $games);

        $teams = [];
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT * FROM %n WHERE [id_game] IN %in ORDER BY [id_team]',
            $system->value . '_teams',
            $ids,
        );
        foreach ($rows as $row) {
            $teams[$row->int('id_game')][] = $row;
        }

        $players = $gameOfPlayer = [];
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT * FROM %n WHERE [id_game] IN %in ORDER BY [id_player]',
            $system->value . '_players',
            $ids,
        );
        foreach ($rows as $row) {
            $players[$row->int('id_game')][] = $row;
            $gameOfPlayer[$row->int('id_player')] = $row->int('id_game');
        }

        $hits = [];
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [h.id_player], [h.id_target], [h.count] FROM %n [h] JOIN %n [p] ON [p.id_player] = [h.id_player]
             WHERE [p.id_game] IN %in ORDER BY [h.id_player], [h.id_target]',
            $system->value . '_hits',
            $system->value . '_players',
            $ids,
        );
        foreach ($rows as $row) {
            $hits[$gameOfPlayer[$row->int('id_player')]][] = $row;
        }

        return array_map(
            static function (LegacyRow $game) use ($system, $teams, $players, $hits): LegacyGame {
                $id = $game->int('id_game');
                return new LegacyGame($system, $game, $teams[$id] ?? [], $players[$id] ?? [], $hits[$id] ?? []);
            },
            $games,
        );
    }
}
