<?php

declare(strict_types=1);

namespace App\Game\Application\Query;

use Lsr\LgDomain\Game\Game;

/**
 * A whole game as stored: the domain aggregate with what LAC keeps beside it.
 */
final readonly class StoredGame
{
    public function __construct(
        public Game $game,
        /** The legacy mode number (`game_modes.id_mode`), until the mode catalogue replaces it */
        public ?int $modeNumber,
    ) {
    }
}
