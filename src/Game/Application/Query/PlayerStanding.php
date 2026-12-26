<?php

declare(strict_types=1);

namespace App\Game\Application\Query;

use DateTimeImmutable;
use Lsr\LgDomain\Game\System;

/**
 * A player of one game, with the value the players were compared by.
 */
final readonly class PlayerStanding
{
    public function __construct(
        public string            $name,
        public int               $vest,
        public ?int              $userId,
        public int               $value,
        public int               $gameId,
        public System            $system,
        public string            $code,
        public DateTimeImmutable $start,
    ) {
    }
}
