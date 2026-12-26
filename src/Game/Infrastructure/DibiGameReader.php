<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameReader;
use App\Game\Application\Query\GameSort;
use App\Game\Application\Query\StoredGame;
use DateTimeInterface;
use Dibi\Exception;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\GameRows;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\Legacy\LegacyRow;

/**
 * Reads whole games of the unified tables in batches. The library's repository loads one game, or the games of one day;
 * lists by any other filter need this. It hydrates with the library's own row mapping, the same way.
 */
final readonly class DibiGameReader implements GameReader
{
    public function __construct(
        private Connection    $db,
        private GameFilterSql $sql,
    ) {
    }

    public function byCode(string $code): ?StoredGame {
        return $this->find(new GameFilter(codes: [$code]), limit: 1)[0] ?? null;
    }

    public function byId(int $id): ?StoredGame {
        return $this->load([...$this->sql->conditions(new GameFilter()), ['[g.id] = %i', $id]], GameSort::Id, true, 1, 0)[0] ?? null;
    }

    public function byStart(System $system, DateTimeInterface ...$starts): ?StoredGame {
        if ($starts === []) {
            return null;
        }
        $conditions = [
            ...$this->sql->conditions(new GameFilter(systems: [$system])),
            ['[g.start] IN %in', array_map(GameRows::date(...), $starts)],
        ];

        return $this->load($conditions, GameSort::Id, false, 1, 0)[0] ?? null;
    }

    public function find(
        GameFilter $filter,
        GameSort   $sort = GameSort::Start,
        bool       $descending = true,
        ?int       $limit = null,
        int        $offset = 0,
    ): array {
        return $this->load($this->sql->conditions($filter), $sort, $descending, $limit, $offset);
    }

    /**
     * @param non-empty-list<list<mixed>> $conditions
     *
     * @return list<StoredGame>
     * @throws Exception
     */
    private function load(array $conditions, GameSort $sort, bool $descending, ?int $limit, int $offset): array {
        $games = [];
        // One transaction, so that no game is read half saved
        $this->db->transaction(function () use (&$games, $conditions, $sort, $descending, $limit, $offset): bool {
            $rows = QueryRows::fetch(
                $this->db,
                'SELECT [g].*, [m.mode_id] AS [legacy_mode] FROM [games] [g]
                 LEFT JOIN [game_legacy_modes] [m] ON [m.game_id] = [g.id]
                 WHERE %and ORDER BY %by %lmt %ofs',
                $conditions,
                $this->sql->order($sort, $descending),
                $limit,
                $offset === 0 ? null : $offset,
            );
            $games = $this->hydrate($rows);

            return true;
        });

        return $games;
    }

    /**
     * @param list<LegacyRow> $gameRows
     *
     * @return list<StoredGame> In the order of the rows
     * @throws Exception
     */
    private function hydrate(array $gameRows): array {
        if ($gameRows === []) {
            return [];
        }
        $idsBySystem = [];
        foreach ($gameRows as $row) {
            $idsBySystem[$row->string('system')][] = $row->int('id');
        }

        $settings = $stats = [];
        foreach ($idsBySystem as $system => $gameIds) {
            $system = System::from($system);
            $table = GameRows::settingsTable($system);
            if ($table !== null) {
                foreach (QueryRows::fetch($this->db, 'SELECT * FROM %n WHERE [game_id] IN %in', $table, $gameIds) as $row) {
                    $settings[$row->int('game_id')] = GameRows::settings($system, $row);
                }
            }
            $table = GameRows::statsTable($system);
            if ($table !== null) {
                $rows = QueryRows::fetch(
                    $this->db,
                    'SELECT [s].* FROM %n [s] JOIN [game_players] [p] ON [p.id] = [s.player_id] WHERE [p.game_id] IN %in',
                    $table,
                    $gameIds,
                );
                foreach ($rows as $row) {
                    $stats[$row->int('player_id')] = GameRows::stats($system, $row);
                }
            }
        }

        /** @var array<int,Game> $games */
        $games = $modes = [];
        foreach ($gameRows as $row) {
            $id = $row->int('id');
            $games[$id] = GameRows::game($row, $settings[$id] ?? null);
            $modes[$id] = $row->intOrNull('legacy_mode');
        }
        $gameIds = array_keys($games);

        $teams = [];
        foreach (QueryRows::fetch($this->db, 'SELECT * FROM [game_teams] WHERE [game_id] IN %in ORDER BY [id]', $gameIds) as $row) {
            $team = GameRows::team($row);
            $games[$row->int('game_id')]->addTeam($team);
            $teams[$row->int('id')] = $team;
        }

        $players = [];
        foreach (QueryRows::fetch($this->db, 'SELECT * FROM [game_players] WHERE [game_id] IN %in ORDER BY [id]', $gameIds) as $row) {
            $game = $games[$row->int('game_id')];
            $player = GameRows::player($game->system, $row, $stats[$row->int('id')] ?? null);
            $teamId = $row->intOrNull('team_id');
            $game->addPlayer($player, $teamId === null ? null : $teams[$teamId]);
            $players[$row->int('id')] = $player;
        }

        $hits = QueryRows::fetch(
            $this->db,
            'SELECT [h.player_id], [h.target_id], [h.count] FROM [game_hits] [h] JOIN [game_players] [p] ON [p.id] = [h.player_id]
             WHERE [p.game_id] IN %in ORDER BY [h.player_id], [h.target_id]',
            $gameIds,
        );
        foreach ($hits as $row) {
            $players[$row->int('player_id')]->addHits($players[$row->int('target_id')], $row->int('count'));
        }

        $stored = [];
        foreach ($games as $id => $game) {
            $stored[] = new StoredGame($game, $modes[$id]);
        }

        return $stored;
    }
}
