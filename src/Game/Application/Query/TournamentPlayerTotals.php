<?php

declare(strict_types=1);

namespace App\Game\Application\Query;

use Lsr\LgDomain\Game\System;

/**
 * One tournament player's numbers over their games of one system.
 */
final readonly class TournamentPlayerTotals
{
    public function __construct(
        public int    $tournamentPlayerId,
        public System $system,
        public int    $games,
        /** Summed over the games */
        public int    $skill,
        /** As the database rounds an average: four decimals */
        public float  $averageSkill,
        public int    $bestAccuracy,
        public int    $shots,
        public int    $hitsOwn,
    ) {
    }
}
