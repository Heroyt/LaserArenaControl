<?php

declare(strict_types=1);

namespace App\Game\Application\LegacyFormat;

use Lsr\LgDomain\Game\Player;

/**
 * A player row of the legacy tables, {@see LegacyRoster}.
 */
final readonly class LegacyPlayer
{
    public function __construct(
        public int         $id,
        public Player      $player,
        public ?LegacyTeam $team,
    ) {
    }
}
