<?php

declare(strict_types=1);

namespace App\Gate\Widgets;

use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameStatistics;
use App\Game\Application\Query\GameTotals;
use App\Game\Application\Query\PlayerStanding;
use App\Game\Application\Query\PlayerValue;
use App\Game\Application\View\PlayerView;
use App\GameModels\Factory\PlayerFactory;
use App\GameModels\Factory\TeamFactory;
use App\GameModels\Game\Player;

trait GeneralStatsData
{
    /**
     * @template P of Player
     * @param  array<string, int[]>  $gameIdsRankable
     * @param  array<string, int[]>  $gameIdsAll
     * @return array{
     *     topScores: P[],
     *     topHits: P|null,
     *     topDeaths: P|null,
     *     topAccuracy: P|null,
     *     topShots: P|null,
     *     gameCount: int<0, max>,
     *     teamCount: int<0, max>,
     *     playerCount: int<0, max>
     *         }
     * @phpstan-ignore method.templateTypeNotInParameter
     */
    protected function getTopPlayersData(array $gameIdsRankable, array $gameIdsAll): array {
        /**
         * @var P[] $topScores
         */
        $topScores = [];
        /**
         * @var P|null $topHits
         */
        $topHits = null;
        /**
         * @var P|null $topDeaths
         */
        $topDeaths = null;
        /**
         * @var P|null $topAccuracy
         */
        $topAccuracy = null;
        /**
         * @var P|null $topShots
         */
        $topShots = null;

        if ( ! empty($gameIdsRankable)) {
            /** @var P[] $topScores */
            $topScores = $this->getTopPlayers('score', 3, $gameIdsRankable);
            /** @var P $topHits */
            $topHits = $this->getTopPlayer('hits', $gameIdsRankable);
            /** @var P $topDeaths */
            $topDeaths = $this->getTopPlayer('deaths', $gameIdsRankable);
            /** @var P $topAccuracy */
            $topAccuracy = $this->getTopPlayer('accuracy', $gameIdsRankable, conditions: [['[shots] >= 50']]);
            /** @var P $topShots */
            $topShots = $this->getTopPlayer('shots', $gameIdsRankable);
        }

        $gameCount = $this->getGameCount($gameIdsAll);
        $teamCount = $this->getTeamCount($gameIdsAll);
        $playerCount = $this->getPlayerCount($gameIdsAll);

        return [
            'topScores'   => $topScores,
            'topHits'     => $topHits,
            'topDeaths'   => $topDeaths,
            'topAccuracy' => $topAccuracy,
            'topShots'    => $topShots,
            'gameCount'   => $gameCount,
            'teamCount'   => $teamCount,
            'playerCount' => $playerCount,
        ];
    }

    /**
     * {@see self::getTopPlayersData()} from the unified tables.
     *
     * @param GameFilter|null $best The games the best players are taken from; null for none
     * @param GameTotals $totals Of all the games
     * @param GameFilter|null $fallback Taken when $best has no player
     *
     * @return array{
     *     topScores: list<PlayerView>,
     *     topHits: PlayerView|null,
     *     topDeaths: PlayerView|null,
     *     topAccuracy: PlayerView|null,
     *     topShots: PlayerView|null,
     *     gameCount: int,
     *     teamCount: int,
     *     playerCount: int
     * }
     */
    protected function getUnifiedTopPlayersData(
        GameStatistics  $statistics,
        StandingPlayers $players,
        ?GameFilter     $best,
        GameTotals      $totals,
        ?GameFilter     $fallback = null,
    ): array {
        $scores = [];
        $standings = [];
        if ($best !== null) {
            $scores = $statistics->top($best, PlayerValue::Score, 3);
            // The games asked for have no player: the others count. Asked for by their best, not counted before.
            if ($scores === [] && $fallback !== null) {
                $best = $fallback;
                $scores = $statistics->top($best, PlayerValue::Score, 3);
            }
            $standings = array_filter([
                'topHits'     => $statistics->top($best, PlayerValue::Hits)[0] ?? null,
                'topDeaths'   => $statistics->top($best, PlayerValue::Deaths)[0] ?? null,
                'topAccuracy' => $statistics->top($best, PlayerValue::Accuracy, minShots: 50)[0] ?? null,
                'topShots'    => $statistics->top($best, PlayerValue::Shots)[0] ?? null,
            ]);
        }
        /** @var array<int|string,PlayerStanding> $all */
        $all = [...$scores, ...$standings];
        $found = $players->of($all);

        return [
            'topScores'   => array_values(array_intersect_key($found, $scores)),
            'topHits'     => $found['topHits'] ?? null,
            'topDeaths'   => $found['topDeaths'] ?? null,
            'topAccuracy' => $found['topAccuracy'] ?? null,
            'topShots'    => $found['topShots'] ?? null,
            'gameCount'   => $totals->games,
            'teamCount'   => $totals->teams,
            'playerCount' => $totals->players,
        ];
    }

    /**
     * @param  non-empty-string  $statType
     * @param  array<string,int[]>  $gameIds
     * @param  bool  $desc
     * @param  array{0:string,1?:mixed,2?:mixed,3?:mixed}[]  $conditions
     * @return Player[]
     * @phpstan-ignore missingType.generics
     */
    protected function getTopPlayers(
        string $statType,
        int    $count,
        array  $gameIds,
        bool   $desc = true,
        array  $conditions = [],
    ): array {
        $q = PlayerFactory::queryPlayers($gameIds)
            ->orderBy('%n', $statType);
        if ($desc) {
            $q->desc();
        }
        if ( ! empty($conditions)) {
            $q->where('%and', $conditions);
        }
        $q->limit($count);
        /** @var object{id_player:int,system:string}[] $topPlayers */
        $topPlayers = $q->fetchAll(cache: false);
        $players = [];
        foreach ($topPlayers as $topPlayer) {
            $player = PlayerFactory::getById(
                (int)$topPlayer->id_player,
                ['system' => (string)$topPlayer->system],
            );
            if ($player !== null) {
                $players[] = $player;
            }
        }
        return $players;
    }

    /**
     * @param  non-empty-string  $statType
     * @param  array<string,int[]>  $gameIds
     * @param  bool  $desc
     * @param  array{0:string,1?:mixed,2?:mixed,3?:mixed}[]  $conditions
     * @return Player|null
     * @phpstan-ignore missingType.generics
     */
    protected function getTopPlayer(
        string $statType,
        array  $gameIds,
        bool   $desc = true,
        array  $conditions = [],
    ): ?Player {
        $q = PlayerFactory::queryPlayers($gameIds)
            ->orderBy('%n', $statType);
        if ($desc) {
            $q->desc();
        }
        if ( ! empty($conditions)) {
            $q->where('%and', $conditions);
        }
        /** @var null|object{id_player:int,system:string} $topPlayer */
        $topPlayer = $q->fetch(cache: false);
        if (isset($topPlayer)) {
            return PlayerFactory::getById(
                (int)$topPlayer->id_player,
                ['system' => (string)$topPlayer->system],
            );
        }
        return null;
    }

    /**
     * @param  array<string, int[]>  $gameIdsAll
     * @return int<0, max>
     */
    protected function getGameCount(array $gameIdsAll): int {
        $count = (int) array_reduce($gameIdsAll, static fn ($value, $games) => $value + count($games), 0);
        assert($count >= 0);
        return $count;
    }

    /**
     * @param  array<string, int[]>  $gameIds
     * @return int<0, max>
     */
    protected function getTeamCount(array $gameIds): int {
        if (empty($gameIds)) {
            return 0;
        }
        $count = TeamFactory::queryTeams($gameIds)->count();
        assert($count >= 0);
        return $count;
    }

    /**
     * @param  array<string, int[]>  $gameIds
     * @return int<0, max>
     */
    protected function getPlayerCount(array $gameIds): int {
        if (empty($gameIds)) {
            return 0;
        }
        $count = PlayerFactory::queryPlayers($gameIds)->count();
        assert($count >= 0);
        return $count;
    }
}
