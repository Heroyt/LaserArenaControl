<?php

declare(strict_types=1);

namespace App\Game\Application\Query;

use DateTimeInterface;
use Lsr\LgDomain\Game\GameType;
use Lsr\LgDomain\Game\System;

/**
 * Which games a query works with. Nothing set means every game of the systems the arena supports.
 */
final readonly class GameFilter
{
    /**
     * @param list<System>|null $systems Null takes every system the arena supports, an empty list none
     * @param DateTimeInterface|null $from First day the games may start on (the time of day is ignored)
     * @param DateTimeInterface|null $to Last day the games may start on
     * @param bool $finished Only games that have ended
     * @param list<string>|null $codes
     * @param list<int>|null $modeNumbers Legacy mode numbers (`game_modes.id_mode`)
     * @param list<int>|null $groupIds Games of any of these groups
     * @param bool|null $rankable Whether the game's legacy mode is rankable; a game without a mode is in neither, unless
     *                            $orWithoutMode takes it
     * @param bool|null $synced Whether the game was sent to LaserLiga
     * @param bool|null $inTournament Whether a tournament match points to the game
     * @param bool $orWithoutMode With $rankable: take the games without a legacy mode too
     */
    public function __construct(
        public ?array             $systems = null,
        public ?DateTimeInterface $from = null,
        public ?DateTimeInterface $to = null,
        public bool               $finished = false,
        public ?array             $codes = null,
        public ?int               $groupId = null,
        public ?GameType          $type = null,
        public ?array             $modeNumbers = null,
        public ?bool              $rankable = null,
        public ?bool              $synced = null,
        public ?bool              $inTournament = null,
        public bool               $orWithoutMode = false,
        /** Only the games that a match of this tournament points to */
        public ?int               $tournamentId = null,
        public ?array             $groupIds = null,
    ) {
    }
}
