<?php

declare(strict_types=1);

namespace App\Game\Application\Query;

use App\Game\Application\LegacyFormat\LegacyGameData;

/**
 * What a migrated game was called in the legacy tables, and what LAC links to a game beside the unified tables. Today's
 * JSON of a game names both ({@see LegacyGameData}).
 */
interface LegacyLookup
{
    /**
     * The legacy ids of games, teams and players the migration wrote. A game written since has none.
     *
     * @param list<int> $gameIds Ids of the unified tables
     * @param list<int> $teamIds
     * @param list<int> $playerIds
     *
     * @return array{game:array<int,int>,team:array<int,int>,player:array<int,int>} Legacy id by unified id
     */
    public function legacyIds(array $gameIds, array $teamIds, array $playerIds): array;

    /**
     * @param list<string> $codes
     *
     * @return array<string,int> The table each game was played at, by game code (`table_games`)
     */
    public function tableIds(array $codes): array;
}
