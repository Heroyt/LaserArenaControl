<?php

declare(strict_types=1);

namespace App\Game\Application\LegacyFormat;

/**
 * A team row of the legacy tables, {@see LegacyRoster}.
 */
final readonly class LegacyTeam
{
    public function __construct(
        public int    $id,
        public int    $color,
        public string $name,
        public int    $score,
        public ?int   $bonus,
        public int    $position,
        public ?int   $tournamentTeamId,
        public int    $playerCount,
    ) {
    }
}
