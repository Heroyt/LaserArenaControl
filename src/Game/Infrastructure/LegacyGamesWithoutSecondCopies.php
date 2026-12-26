<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Dibi\Exception;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\Migration\DibiLegacyGameSource;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\Legacy\LegacyGame;
use Lsr\LgDomain\Migration\Legacy\LegacyGameSource;
use Lsr\LgDomain\Migration\Legacy\LegacyRow;
use Throwable;

/**
 * The legacy games of one system without the second copies of a game stored twice: same start, and the same players with
 * the same team colour, score, shots, hits and deaths. Of such copies the one already migrated stays, else the first one
 * sent to LaserLiga, else the first. The kept copy takes over from the others what it lacks and they have (the account of
 * a player, group, music, mode, table, photo code, tournament links); where both have a value and they differ, the kept
 * one stays. The legacy tables are only read.
 */
final readonly class LegacyGamesWithoutSecondCopies implements LegacyGameSource
{
    /** Columns a kept copy takes over when its own are empty, with their names in the output */
    private const array GAME_VALUES = [
        'id_mode'       => 'mode',
        'mode_name'     => 'mode name',
        'game_type'     => 'game type',
        'id_group'      => 'group',
        'id_table'      => 'table',
        'id_music'      => 'music',
        'photos_secret' => 'photo code',
    ];
    private const array PLAYER_VALUES = ['id_user' => 'account', 'id_tournament_player' => 'tournament player'];
    private const array TEAM_VALUES = ['id_tournament_team' => 'tournament team'];

    /**
     * @param array<int,LegacySecondCopy> $secondCopies The games left out, by their legacy id, ascending
     * @param array<int,array{game:array<string,scalar|null>,players:array<int,array<string,scalar|null>>,teams:array<int,array<string,scalar|null>>}> $takeOvers
     *                                                  What a kept game takes over, by its legacy id; players by vest, teams by colour
     * @param list<string> $takenOver What was taken over, one line each
     * @param list<string> $conflicts Values in which a left-out copy differs from the kept one, one line each
     * @param array<string,int> $tableLinks The table of a left-out copy, by the code of the kept one that has none
     * @param array<string,string> $tournamentCodes The code of a tournament match's game to replace, with the kept one
     */
    private function __construct(
        private LegacyGameSource $games,
        public System            $system,
        public array             $secondCopies,
        private array            $takeOvers,
        public array             $takenOver,
        public array             $conflicts,
        public array             $tableLinks,
        public array             $tournamentCodes,
    ) {
    }

    /**
     * @throws Exception
     */
    public static function of(Connection $db, System $system): self {
        $second = $takeOvers = $takenOver = $conflicts = $tableLinks = $tournamentCodes = [];
        [$copies, $players, $teams, $matches] = self::read($db, $system);

        foreach ($copies as $games) {
            if (count($games) < 2) {
                continue;
            }
            $kept = array_find($games, static fn (LegacyRow $game): bool => $game->bool('migrated'))
                ?? array_find($games, static fn (LegacyRow $game): bool => $game->bool('sync'))
                ?? $games[0];
            $keptId = $kept->int('id_game');
            $keptCode = $kept->string('code');
            $label = sprintf('game %d (%s)', $keptId, $keptCode);
            // The kept rows with everything taken over so far, so that a third copy is compared with them
            $row = $kept->toArray();
            $keptPlayers = $players[$keptId] ?? [];
            $keptTeams = $teams[$keptId] ?? [];
            $takeOver = ['game' => [], 'players' => [], 'teams' => []];

            foreach ($games as $game) {
                // A copy a run without this rule migrated stays: nothing is removed from the new tables
                if ($game === $kept || $game->bool('migrated')) {
                    continue;
                }
                $id = $game->int('id_game');
                $code = $game->string('code');
                $second[$id] = new LegacySecondCopy($id, $code, $keptId, $keptCode, $game->bool('sync'));
                $note = static function (array $taken, array $differ, string $of = '') use (&$takenOver, &$conflicts, $label, $id): void {
                    foreach ($taken as $name) {
                        $takenOver[] = sprintf('%s: %s%s from game %d', $label, $name, $of, $id);
                    }
                    foreach ($differ as $name) {
                        $conflicts[] = sprintf('%s: %s%s differs in game %d', $label, $name, $of, $id);
                    }
                };

                [$patch, $taken, $differ] = self::compare($row, $game->toArray(), self::GAME_VALUES);
                if (isset($patch['photos_secret'])) {
                    $patch['photos_public'] = $game->toArray()['photos_public'] ?? 0;
                }
                $row = $patch + $row;
                $takeOver['game'] += $patch;
                $note($taken, $differ);
                if (isset($patch['id_table']) && $keptCode !== '') {
                    $tableLinks[$keptCode] = (int) $patch['id_table'];
                }

                foreach ($players[$id] ?? [] as $vest => $player) {
                    [$patch, $taken, $differ] = self::compare($keptPlayers[$vest] ?? [], $player, self::PLAYER_VALUES);
                    $keptPlayers[$vest] = $patch + ($keptPlayers[$vest] ?? []);
                    $takeOver['players'][$vest] = ($takeOver['players'][$vest] ?? []) + $patch;
                    $note($taken, $differ, ' of vest ' . $vest);
                }
                foreach ($teams[$id] ?? [] as $color => $team) {
                    if ( ! isset($keptTeams[$color])) {
                        continue;
                    }
                    [$patch, $taken, $differ] = self::compare($keptTeams[$color], $team, self::TEAM_VALUES);
                    $keptTeams[$color] = $patch + $keptTeams[$color];
                    $takeOver['teams'][$color] = ($takeOver['teams'][$color] ?? []) + $patch;
                    $note($taken, $differ, ' of the team of colour ' . $color);
                }

                if ($code !== '' && $keptCode !== '' && isset($matches[$code])) {
                    if (isset($matches[$keptCode])) {
                        $note([], ['tournament match']);
                    } else {
                        $tournamentCodes[$code] = $keptCode;
                        $matches[$keptCode] = true;
                        $note(['tournament match'], []);
                    }
                }
            }
            $takeOvers[$keptId] = $takeOver;
        }
        ksort($second);

        return new self(new DibiLegacyGameSource($db), $system, $second, $takeOvers, $takenOver, $conflicts, $tableLinks, $tournamentCodes);
    }

    /** @return array<int,int> The mode numbers kept games without one take over from a second copy, by legacy id */
    public function modesTakenOver(): array {
        $modes = [];
        foreach ($this->takeOvers as $legacyId => $takeOver) {
            if (isset($takeOver['game']['id_mode'])) {
                $modes[$legacyId] = (int) $takeOver['game']['id_mode'];
            }
        }

        return $modes;
    }

    /**
     * @return array<int,int> The group a kept game takes over from a left-out copy, by its legacy id
     */
    public function takenGroups(): array {
        $groups = [];
        foreach ($this->takeOvers as $id => $takeOver) {
            if (isset($takeOver['game']['id_group'])) {
                $groups[$id] = (int) $takeOver['game']['id_group'];
            }
        }

        return $groups;
    }

    /**
     * @return list<LegacyGame>
     * @throws Throwable
     */
    public function gamesAfter(System $system, int $afterLegacyId, int $limit): array {
        assert($system === $this->system);
        // Never an empty page while games follow: the callers stop there
        while (($page = $this->games->gamesAfter($system, $afterLegacyId, $limit)) !== []) {
            $games = array_values(array_filter($page, fn (LegacyGame $game): bool => ! isset($this->secondCopies[$game->id()])));
            if ($games !== []) {
                return array_map($this->withTakenOver(...), $games);
            }
            $afterLegacyId = $page[array_key_last($page)]->id();
        }

        return [];
    }

    /**
     * @return list<int>
     * @throws Throwable
     */
    public function gameIds(System $system, int $afterLegacyId, int $limit): array {
        assert($system === $this->system);
        while (($page = $this->games->gameIds($system, $afterLegacyId, $limit)) !== []) {
            $ids = $this->withoutSecondCopies($page);
            if ($ids !== []) {
                return $ids;
            }
            $afterLegacyId = $page[array_key_last($page)];
        }

        return [];
    }

    /**
     * @param list<int> $legacyIds
     *
     * @return list<LegacyGame>
     * @throws Throwable
     */
    public function games(System $system, array $legacyIds): array {
        assert($system === $this->system);

        return array_map($this->withTakenOver(...), $this->games->games($system, $this->withoutSecondCopies($legacyIds)));
    }

    public function highestLegacyId(System $system): ?int {
        return $this->games->highestLegacyId($system);
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private function withoutSecondCopies(array $ids): array {
        return array_values(array_filter($ids, fn (int $id): bool => ! isset($this->secondCopies[$id])));
    }

    private function withTakenOver(LegacyGame $game): LegacyGame {
        $takeOver = $this->takeOvers[$game->id()] ?? null;
        if ($takeOver === null) {
            return $game;
        }
        $patched = static fn (LegacyRow $row, array $values): LegacyRow => $values === [] ? $row : new LegacyRow($values + $row->toArray());

        return new LegacyGame(
            $game->system,
            $patched($game->game, $takeOver['game']),
            array_map(static fn (LegacyRow $team): LegacyRow => $patched($team, $takeOver['teams'][$team->int('color')] ?? []), $game->teams),
            array_map(static fn (LegacyRow $player): LegacyRow => $patched($player, $takeOver['players'][$player->int('vest')] ?? []), $game->players),
            $game->hits,
        );
    }

    /**
     * @param array<string,scalar|null> $kept
     * @param array<string,scalar|null> $copy
     * @param array<string,string>      $values Column => name
     *
     * @return array{array<string,scalar|null>, list<string>, list<string>} What the kept row takes over, the names of it,
     *                                                                     and the names of the values that differ
     */
    private static function compare(array $kept, array $copy, array $values): array {
        $patch = $taken = $differ = [];
        foreach ($values as $column => $name) {
            $other = $copy[$column] ?? null;
            if ($other === null) {
                continue;
            }
            $own = $kept[$column] ?? null;
            if ($own === null) {
                $patch[$column] = $other;
                $taken[] = $name;
            } elseif ((string) $own !== (string) $other) {
                $differ[] = $name;
            }
        }

        return [$patch, $taken, $differ];
    }

    /**
     * The games that share their start, grouped as copies, with their players by vest and teams by colour, and the codes
     * of them that a tournament match points to.
     *
     * @return array{array<string,list<LegacyRow>>, array<int,array<int,array<string,scalar|null>>>, array<int,array<int,array<string,scalar|null>>>, array<string,true>}
     * @throws Exception
     */
    private static function read(Connection $db, System $system): array {
        $sameStart = QueryRows::fetch(
            $db,
            "SELECT [g].*, [m.id] IS NOT NULL AS [migrated]
             FROM %n [g]
             JOIN (SELECT [start] FROM %n WHERE [start] IS NOT NULL GROUP BY [start] HAVING COUNT(*) > 1) [s] ON [s.start] = [g.start]
             LEFT JOIN [game_legacy_ids] [m] ON [m.entity] = 'game' AND [m.system] = %s AND [m.legacy_id] = [g.id_game]
             ORDER BY [g.id_game]",
            $system->value . '_games',
            $system->value . '_games',
            $system->value,
        );
        if ($sameStart === []) {
            return [[], [], [], []];
        }
        $ids = array_map(static fn (LegacyRow $game): int => $game->int('id_game'), $sameStart);

        $players = $results = [];
        $rows = QueryRows::fetch(
            $db,
            'SELECT [p].*, [t.color] FROM %n [p] LEFT JOIN %n [t] ON [t.id_team] = [p.id_team]
             WHERE [p.id_game] IN %in ORDER BY [p.id_game], [p.vest], [p.id_player]',
            $system->value . '_players',
            $system->value . '_teams',
            $ids,
        );
        foreach ($rows as $row) {
            $players[$row->int('id_game')][$row->int('vest')] = $row->toArray();
            $results[$row->int('id_game')][] = array_map($row->stringOrNull(...), ['vest', 'name', 'color', 'score', 'shots', 'hits', 'deaths']);
        }

        $teams = [];
        foreach (QueryRows::fetch($db, 'SELECT * FROM %n WHERE [id_game] IN %in ORDER BY [id_team]', $system->value . '_teams', $ids) as $row) {
            $teams[$row->int('id_game')][$row->int('color')] = $row->toArray();
        }

        $copies = $codes = $matches = [];
        foreach ($sameStart as $game) {
            $copies[$game->string('start') . serialize($results[$game->int('id_game')] ?? [])][] = $game;
            $codes[] = $game->string('code');
        }
        foreach (QueryRows::fetch($db, 'SELECT [code] FROM [tournament_games] WHERE [code] IN %in', $codes) as $row) {
            $matches[$row->string('code')] = true;
        }

        return [$copies, $players, $teams, $matches];
    }
}
