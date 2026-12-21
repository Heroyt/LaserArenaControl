<?php

declare(strict_types=1);

namespace App\DataObjects\Import;

use DateTimeInterface;

readonly class ResultGameStatus
{
    public ResultGameStatusState $state;

    public function __construct(
        public string             $system,
        public ?int               $fileNumber = null,
        public ?int               $playerCount = null,
        public ?DateTimeInterface $loadedAt = null,
        public ?DateTimeInterface $playStartedAt = null,
        public ?DateTimeInterface $playEndedAt = null,
        public ?DateTimeInterface $realEndedAt = null,
        public ?DateTimeInterface $importedAt = null,
        ?ResultGameStatusState    $state = null,
    ) {
        $this->state = $state ?? self::deriveState($loadedAt, $playStartedAt, $playEndedAt, $realEndedAt);
    }

    private static function deriveState(
        ?DateTimeInterface $loadedAt,
        ?DateTimeInterface $playStartedAt,
        ?DateTimeInterface $playEndedAt,
        ?DateTimeInterface $realEndedAt,
    ): ResultGameStatusState {
        if ($realEndedAt !== null || $playEndedAt !== null) {
            return ResultGameStatusState::FINISHED;
        }

        if ($playStartedAt !== null) {
            return ResultGameStatusState::STARTED;
        }

        if ($loadedAt !== null) {
            return ResultGameStatusState::LOADED;
        }

        return ResultGameStatusState::UNKNOWN;
    }

    public static function unknown(string $system): self {
        return new self($system, state: ResultGameStatusState::UNKNOWN);
    }

    /**
     * The file has a GAME record and every one of its dates (GAME load and download, TIMING play start, play end and
     * real end) is either empty or on 2000-01-01 (any time of that day), i.e. the console clock was never set. A game
     * with at least one real date, such as a merely loaded game with a real load date, is not affected.
     */
    public function hasUnsetClock(): bool {
        return $this->fileNumber !== null
            && self::isUnsetDate($this->loadedAt)
            && self::isUnsetDate($this->importedAt)
            && self::isUnsetDate($this->playStartedAt)
            && self::isUnsetDate($this->playEndedAt)
            && self::isUnsetDate($this->realEndedAt);
    }

    private static function isUnsetDate(?DateTimeInterface $date): bool {
        return $date === null || $date->format('Ymd') === '20000101';
    }
}
