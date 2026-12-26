<?php

declare(strict_types=1);

namespace App\Game\Application\Query;

/**
 * Whole games, with their settings, teams, players, statistics and hits. A call costs a fixed number of queries,
 * however many games it returns. Nothing is cached: a screen caches what it renders.
 */
interface GameReader
{
    public function byCode(string $code): ?StoredGame;

    public function byId(int $id): ?StoredGame;

    /**
     * @param int<0,max>|null $limit
     * @param int<0,max> $offset
     *
     * @return list<StoredGame> In the order asked for
     */
    public function find(
        GameFilter $filter,
        GameSort   $sort = GameSort::Start,
        bool       $descending = true,
        ?int       $limit = null,
        int        $offset = 0,
    ): array;
}
