<?php

declare(strict_types=1);

namespace App\Game\Application\Query;

/**
 * Lists and counts of games, without loading them.
 */
interface GameIndex
{
    /** The cache tags of everything that changes when a game is added or removed: a writer of games cleans them */
    public const array CACHE_TAGS = ['games', 'games/counts'];

    /**
     * @param int<0,max>|null $limit
     * @param int<0,max> $offset
     *
     * @return list<GameRow>
     */
    public function rows(
        GameFilter $filter,
        GameSort   $sort = GameSort::Start,
        bool       $descending = true,
        ?int       $limit = null,
        int        $offset = 0,
    ): array;

    /** @return int<0,max> */
    public function count(GameFilter $filter): int;

    /**
     * Cached until a game is added or removed.
     *
     * @return array<string,int> Games by their day (`Y-m-d`), the earliest first
     */
    public function countsPerDay(GameFilter $filter): array;
}
