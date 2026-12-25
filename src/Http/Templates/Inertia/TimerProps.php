<?php

declare(strict_types=1);

namespace App\Http\Templates\Inertia;

/** The settings of the game clock (settings of the gate screens). */
final readonly class TimerProps
{
    /**
     * @param int $offset Seconds added to the end of a game
     * @param int $idleShowAfter Minutes left from which the idle screen shows the clock
     */
    public function __construct(
        public int $offset,
        public int $idleShowAfter,
    ) {
    }
}
