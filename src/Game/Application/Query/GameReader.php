<?php

declare(strict_types=1);

namespace App\Game\Application\Query;

use DateTimeInterface;
use Lsr\LgDomain\Game\System;

/**
 * Whole games, with their settings, teams, players, statistics and hits. A call costs a fixed number of queries,
 * however many games it returns. Nothing is cached: a screen caches what it renders.
 */
interface GameReader
{
    public function byCode(string $code): ?StoredGame;

    public function byId(int $id): ?StoredGame;

    /**
     * The game of the system that started at one of these times: how the import knows a result file written again. When
     * more games started then, the one stored first.
     */
    public function byStart(System $system, DateTimeInterface ...$starts): ?StoredGame;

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
