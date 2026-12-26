<?php

declare(strict_types=1);

namespace App\Game\Application\View;

/**
 * How often a player of a {@see GameView} hit another, as the legacy hit models say it.
 */
final class HitView
{
    public function __construct(
        public readonly PlayerView $playerTarget,
        public int                 $count,
    ) {
    }
}
