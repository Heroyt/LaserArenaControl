<?php

declare(strict_types=1);

namespace App\Game\Application\Query;

use DateTimeImmutable;
use Lsr\LgDomain\Game\GameType;
use Lsr\LgDomain\Game\System;

/**
 * A game in a list that does not need its teams and players.
 */
final readonly class GameRow
{
    public function __construct(
        public int                $id,
        public System             $system,
        public string             $code,
        public DateTimeImmutable  $start,
        public ?DateTimeImmutable $end,
        public GameType           $type,
        public ?string            $modeName,
        public ?int               $modeNumber,
        public ?int               $groupId,
        public ?int               $musicId,
        public ?DateTimeImmutable $syncedAt,
    ) {
    }
}
