<?php

declare(strict_types=1);

namespace App\Agent\Timeline;

use DateTimeImmutable;

/**
 * One live event as LAC kept it: the agent's message and which game of the feed it belongs to.
 */
final readonly class KeptEvent
{
    /**
     * @param string|null $at The agent's observation (UTC, ms); null when the message said none
     * @param string|null $gameFile Name of the console's game file without its extension
     * @param string|null $gameStart The console's start of the game (local time, no zone)
     * @param array<array-key,mixed> $data The payload of the event
     */
    public function __construct(
        public int               $systemId,
        public string            $run,
        public int               $gameSeq,
        public int               $seq,
        public string            $event,
        public ?string           $at,
        public DateTimeImmutable $receivedAt,
        public ?string           $gameFile,
        public ?string           $gameStart,
        public array             $data,
        public ?string           $gameCode = null,
    ) {
    }

    /** What tells the games of the feed apart: the agent numbers them within one run. */
    public function feedGame(): string {
        return $this->systemId . '|' . $this->run . '|' . $this->gameSeq;
    }
}
