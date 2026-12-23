<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use DateTimeImmutable;
use DateTimeInterface;
use Dibi\Exception;
use Dibi\UniqueConstraintViolationException;
use Lsr\Db\Connection;
use Lsr\LgDomain\Exception\DuplicateGameCode;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\Legacy\LegacyRow;
use Lsr\LgDomain\Migration\Verify\MigratedGameReader;
use Lsr\LgDomain\Repository\GameRepository;
use SplObjectStorage;
use Throwable;

/**
 * The games of the unified schema (ADR-P04): `games` with its settings, teams, players, statistics and hit matrix.
 * The snapshot and the timeline of a game hang on the same row but are not part of the aggregate: saving leaves them,
 * removing the game deletes them with it.
 *
 * Nothing is cached. A game is read and written in one transaction, so a reader never sees half of a save.
 */
final readonly class DibiGameRepository implements GameRepository, MigratedGameReader
{
    public function __construct(private Connection $db) {
    }

    public function find(int $id): ?Game {
        return $this->load('[id] = %i', $id)[0] ?? null;
    }

    /** The migration verifies what is stored, not what it held in memory. */
    public function read(int $gameId): ?Game {
        return $this->find($gameId);
    }

    public function findByCode(string $code): ?Game {
        return $this->load('[code] = %s', $code)[0] ?? null;
    }

    public function findByStart(System $system, DateTimeInterface $start, ?int $arenaId = null): ?Game {
        return $this->load(
            '[system] = %s AND [start] = %s %SQL ORDER BY [id] LIMIT 1',
            $system->value,
            GameRows::date($start),
            $this->arenaCondition($arenaId),
        )[0] ?? null;
    }

    public function startedOn(DateTimeInterface $day, ?int $arenaId = null): array {
        $from = DateTimeImmutable::createFromInterface($day)->setTime(0, 0);

        return $this->load(
            '[start] >= %s AND [start] < %s %SQL ORDER BY [start], [id]',
            GameRows::date($from),
            GameRows::date($from->modify('+1 day')),
            $this->arenaCondition($arenaId),
        );
    }

    /**
     * @throws Throwable
     */
    public function save(Game $game): void {
        $gameId = 0;
        /** @var SplObjectStorage<object,int> $ids Ids of the teams and players, assigned only once all is written */
        $ids = new SplObjectStorage();
        try {
            $this->db->transaction(function () use ($game, &$gameId, $ids): bool {
                $gameId = $this->saveGame($game);
                $this->saveSettings($game, $gameId);
                $this->saveTeams($game, $gameId, $ids);
                $this->savePlayers($game, $gameId, $ids);
                return true;
            });
        } catch (UniqueConstraintViolationException $e) {
            if ($this->db->query('SELECT 1 FROM [games] WHERE [code] = %s AND [id] <> %i', $game->code, $game->id ?? 0)->fetchSingle() !== null) {
                throw DuplicateGameCode::of($game->code);
            }
            throw $e;
        }

        $game->assignId($gameId);
        foreach ($game->teams() as $team) {
            $team->assignId($ids[$team]);
        }
        foreach ($game->players() as $player) {
            $player->assignId($ids[$player]);
        }
    }

    public function remove(Game $game): void {
        if ($game->id !== null) {
            // Everything of the game cascades from its row.
            $this->db->delete('games', ['[id] = %i', $game->id]);
        }
    }

    /**
     * @throws Exception
     */
    private function saveGame(Game $game): int {
        $values = GameRows::gameValues($game);
        if ($game->id === null) {
            $this->db->insert('games', $values);
            return $this->db->getInsertId();
        }
        if ($this->db->query('SELECT 1 FROM [games] WHERE [id] = %i FOR UPDATE', $game->id)->fetchSingle() === null) {
            $this->db->insert('games', ['id' => $game->id] + $values);
            return $game->id;
        }
        $this->db->update('games', $values, ['[id] = %i', $game->id]);
        // The children are written again, with the ids they have. Statistics and hits go with their players.
        $this->db->delete('game_players', ['[game_id] = %i', $game->id]);
        $this->db->delete('game_teams', ['[game_id] = %i', $game->id]);
        $settingsTable = GameRows::settingsTable($game->system);
        if ($settingsTable !== null) {
            $this->db->delete($settingsTable, ['[game_id] = %i', $game->id]);
        }

        return $game->id;
    }

    /**
     * @throws Exception
     */
    private function saveSettings(Game $game, int $gameId): void {
        $table = GameRows::settingsTable($game->system);
        $values = GameRows::settingsValues($game->settings);
        if ($table !== null && $values !== null) {
            $this->db->insert($table, ['game_id' => $gameId] + $values);
        }
    }

    /**
     * @param SplObjectStorage<object,int> $ids
     *
     * @throws Exception
     */
    private function saveTeams(Game $game, int $gameId, SplObjectStorage $ids): void {
        foreach ($game->teams() as $team) {
            $values = ['game_id' => $gameId] + GameRows::teamValues($team);
            if ($team->id !== null) {
                $values['id'] = $team->id;
            }
            $this->db->insert('game_teams', $values);
            $ids[$team] = $team->id ?? $this->db->getInsertId();
        }
    }

    /**
     * @param SplObjectStorage<object,int> $ids With the ids of the game's teams
     *
     * @throws Exception
     */
    private function savePlayers(Game $game, int $gameId, SplObjectStorage $ids): void {
        $stats = [];
        foreach ($game->players() as $player) {
            $values = ['game_id' => $gameId, 'team_id' => $player->team === null ? null : $ids[$player->team]]
                + GameRows::playerValues($player);
            if ($player->id !== null) {
                $values['id'] = $player->id;
            }
            $this->db->insert('game_players', $values);
            $playerId = $player->id ?? $this->db->getInsertId();
            $ids[$player] = $playerId;

            $playerStats = GameRows::statsValues($player->stats);
            if ($playerStats !== null) {
                $stats[] = ['player_id' => $playerId] + $playerStats;
            }
        }
        $statsTable = GameRows::statsTable($game->system);
        if ($statsTable !== null && $stats !== []) {
            $this->db->insert($statsTable, ...$stats);
        }

        $hits = [];
        foreach ($game->players() as $player) {
            foreach ($player->hitsOnPlayers() as $hit) {
                // Zero counts are rows of the matrix too: trophies read them.
                $hits[] = ['player_id' => $ids[$player], 'target_id' => $ids[$hit->target], 'count' => $hit->count];
            }
        }
        if ($hits !== []) {
            $this->db->insert('game_hits', ...$hits);
        }
    }

    /** For `%SQL`, which takes the text as it is: identifiers are quoted here, not by dibi. */
    private function arenaCondition(?int $arenaId): string {
        return $arenaId === null ? '' : 'AND `arena_id` = ' . $arenaId;
    }

    /**
     * @param string $condition What follows WHERE, with dibi placeholders for $args
     *
     * @return list<Game>
     * @throws Exception
     */
    private function load(string $condition, mixed ...$args): array {
        $games = [];
        $this->db->transaction(function () use (&$games, $condition, $args): bool {
            $games = $this->hydrate(QueryRows::fetch($this->db, 'SELECT * FROM [games] WHERE ' . $condition, ...$args));
            return true;
        });

        return $games;
    }

    /**
     * @param list<LegacyRow> $gameRows
     *
     * @return list<Game> In the order of the rows, loaded with a fixed number of queries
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

        $settings = [];
        $stats = [];
        foreach ($idsBySystem as $system => $gameIds) {
            $system = System::from($system);
            $settingsTable = GameRows::settingsTable($system);
            if ($settingsTable !== null) {
                foreach (QueryRows::fetch($this->db, 'SELECT * FROM %n WHERE [game_id] IN %in', $settingsTable, $gameIds) as $row) {
                    $settings[$row->int('game_id')] = GameRows::settings($system, $row);
                }
            }
            $statsTable = GameRows::statsTable($system);
            if ($statsTable !== null) {
                $rows = QueryRows::fetch(
                    $this->db,
                    'SELECT [s.*] FROM %n [s] JOIN [game_players] [p] ON [p.id] = [s.player_id] WHERE [p.game_id] IN %in',
                    $statsTable,
                    $gameIds,
                );
                foreach ($rows as $row) {
                    $stats[$row->int('player_id')] = GameRows::stats($system, $row);
                }
            }
        }

        $games = [];
        foreach ($gameRows as $row) {
            $games[$row->int('id')] = GameRows::game($row, $settings[$row->int('id')] ?? null);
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

        return array_values($games);
    }
}
