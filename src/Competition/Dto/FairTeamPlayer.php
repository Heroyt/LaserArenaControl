<?php

declare(strict_types=1);

namespace App\Competition\Dto;

use App\Competition\Models\Player;

final class FairTeamPlayer
{
    public function __construct(
        public readonly Player $player,
        public int             $score,
    ) {
    }
}
