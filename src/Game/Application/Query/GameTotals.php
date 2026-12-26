<?php

declare(strict_types=1);

namespace App\Game\Application\Query;

final readonly class GameTotals
{
    public function __construct(
        public int $games,
        public int $players,
        public int $teams,
    ) {
    }
}
