<?php

declare(strict_types=1);

namespace App\Game\Application\Query;

/**
 * Numbers over the games of a period: one query each, over every game the filter takes. Nothing is cached.
 */
interface GameStatistics
{
    public function totals(GameFilter $filter): GameTotals;

    /**
     * The players with the highest value, the best first; of equal values the earlier one. One player per row: the
     * same name appears once for every game.
     *
     * @param positive-int $limit
     * @param int $minShots Leave out players with fewer shots
     *
     * @return list<PlayerStanding>
     */
    public function top(GameFilter $filter, PlayerValue $value, int $limit = 1, int $minShots = 0): array;

    /**
     * Every player's values in the games, to place any number of them without another query.
     */
    public function places(GameFilter $filter): PlayerPlaces;

    /** @return array<int,int> Games by their music mode id, the most played first */
    public function musicCounts(GameFilter $filter): array;

    /**
     * What each of the tournament players did in their games of the filter: one entry per system and player, ordered
     * by both.
     *
     * @param list<int> $tournamentPlayerIds
     *
     * @return list<TournamentPlayerTotals>
     */
    public function tournamentPlayers(GameFilter $filter, array $tournamentPlayerIds): array;
}
