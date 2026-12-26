<?php

declare(strict_types=1);

namespace App\Game\Application\Query;

final readonly class RegressionSample
{
    public function __construct(
        public float $value,
        public int   $teammates,
        public int   $enemies,
        /** Whole minutes from the start of the game to its end */
        public int   $gameLength,
    ) {
    }
}
