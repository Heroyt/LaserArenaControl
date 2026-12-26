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
 * sent to LaserLiga, else the first. The legacy tables are only read.
 */
final readonly class LegacyGamesWithoutSecondCopies implements LegacyGameSource
{
    /**
     * @param array<int,LegacySecondCopy> $secondCopies The games left out, by their legacy id, ascending
     */
    private function __construct(
        private LegacyGameSource $games,
        public System            $system,
        public array             $secondCopies,
    ) {
    }

    /**
     * @throws Exception
     */
    public static function of(Connection $db, System $system): self {
        return new self(new DibiLegacyGameSource($db), $system, self::find($db, $system));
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
                return $games;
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

        return $this->games->games($system, $this->withoutSecondCopies($legacyIds));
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

    /**
     * @return array<int,LegacySecondCopy>
     * @throws Exception
     */
    private static function find(Connection $db, System $system): array {
        $sameStart = QueryRows::fetch(
            $db,
            "SELECT [g.id_game], [g.start], [g.code], [g.sync], [m.id] IS NOT NULL AS [migrated]
             FROM %n [g]
             JOIN (SELECT [start] FROM %n WHERE [start] IS NOT NULL GROUP BY [start] HAVING COUNT(*) > 1) [s] ON [s.start] = [g.start]
             LEFT JOIN [game_legacy_ids] [m] ON [m.entity] = 'game' AND [m.system] = %s AND [m.legacy_id] = [g.id_game]
             ORDER BY [g.id_game]",
            $system->value . '_games',
            $system->value . '_games',
            $system->value,
        );
        if ($sameStart === []) {
            return [];
        }

        $players = [];
        $rows = QueryRows::fetch(
            $db,
            'SELECT [p.id_game], [p.vest], [p.name], [t.color], [p.score], [p.shots], [p.hits], [p.deaths]
             FROM %n [p] LEFT JOIN %n [t] ON [t.id_team] = [p.id_team]
             WHERE [p.id_game] IN %in ORDER BY [p.id_game], [p.vest], [p.id_player]',
            $system->value . '_players',
            $system->value . '_teams',
            array_map(static fn (LegacyRow $game): int => $game->int('id_game'), $sameStart),
        );
        foreach ($rows as $row) {
            $player = $row->toArray();
            unset($player['id_game']);
            $players[$row->int('id_game')][] = $player;
        }

        $copies = [];
        foreach ($sameStart as $game) {
            $copies[$game->string('start') . serialize($players[$game->int('id_game')] ?? [])][] = $game;
        }

        $second = [];
        foreach ($copies as $games) {
            if (count($games) < 2) {
                continue;
            }
            $kept = array_find($games, static fn (LegacyRow $game): bool => $game->bool('migrated'))
                ?? array_find($games, static fn (LegacyRow $game): bool => $game->bool('sync'))
                ?? $games[0];
            foreach ($games as $game) {
                // A copy a run without this rule migrated stays: nothing is removed from the new tables
                if ($game !== $kept && ! $game->bool('migrated')) {
                    $second[$game->int('id_game')] = new LegacySecondCopy(
                        $game->int('id_game'),
                        $game->string('code'),
                        $kept->int('id_game'),
                        $kept->string('code'),
                        $game->bool('sync'),
                    );
                }
            }
        }
        ksort($second);

        return $second;
    }
}
