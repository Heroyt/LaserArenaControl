<?php

declare(strict_types=1);

namespace App\Agent\Live;

/**
 * One `liveEvent` message of the agent (ADR-P19, `docs/protocol.md` of lac-agent): an event of the running game seen on
 * the LMXlink bus. The bus delivers 90 to 97 % of the hits, so this is a live view, never the score (the result file is).
 *
 * A `ranking` carries player names and LaserLiga codes: personal data, kept only in the short-lived live state and
 * never logged.
 */
final readonly class LiveEvent
{
    public const array EVENTS = ['phase', 'remaining', 'hit', 'ranking', 'peers', 'scores', 'power', 'pods', 'lives', 'podHit', 'card', 'noShots'];
    /** The agent drops an event whose payload is larger (a ranking of 63 players is about 6 KiB). */
    public const int MAX_DATA_BYTES = 65536;
    /**
     * The nesting a payload may have, and the depth everything stored decodes with. The payload sits two levels down in a
     * stored event, so a payload that fits here always decodes again.
     */
    public const int MAX_DATA_DEPTH = 28;
    public const int JSON_DEPTH = 32;

    /**
     * @param array<string, mixed> $data The payload of the event, as the agent sent it
     */
    public function __construct(
        public int     $seq,
        public string  $event,
        public array   $data,
        public ?string $at = null,
        public ?int    $gameSeq = null,
        public ?string $game = null,
        public ?string $gameStart = null,
        public bool    $partial = false,
        public ?int    $dropped = null,
        public ?int    $merged = null,
    ) {
    }

    /**
     * @param array<string, mixed> $message
     */
    public static function fromMessage(array $message): ?self {
        $seq = $message['seq'] ?? null;
        $event = $message['event'] ?? null;
        $data = $message['data'] ?? null;
        if ( ! is_int($seq) || $seq < 1 || ! is_string($event) || ! in_array($event, self::EVENTS, true)) {
            return null;
        }
        if ( ! is_array($data) || ($data !== [] && array_is_list($data))) {
            return null;
        }
        /** @var array<string, mixed> $data */
        $encoded = json_encode($data, 0, self::MAX_DATA_DEPTH);
        if ($encoded === false || strlen($encoded) > self::MAX_DATA_BYTES) {
            return null;
        }
        $gameSeq = $message['gameSeq'] ?? null;
        $game = $message['game'] ?? null;
        $at = $message['at'] ?? null;
        $gameStart = $message['gameStart'] ?? null;
        $dropped = $message['dropped'] ?? null;
        $merged = $message['merged'] ?? null;

        return new self(
            $seq,
            $event,
            $data,
            is_string($at) ? mb_substr($at, 0, 40) : null,
            is_int($gameSeq) && $gameSeq >= 0 ? $gameSeq : null,
            is_string($game) && $game !== '' ? mb_substr($game, 0, 100) : null,
            is_string($gameStart) && $gameStart !== '' ? mb_substr($gameStart, 0, 40) : null,
            ($message['partial'] ?? false) === true,
            is_int($dropped) && $dropped > 0 ? $dropped : null,
            is_int($merged) && $merged > 0 ? $merged : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array {
        return [
            'seq'     => $this->seq,
            'at'      => $this->at,
            'gameSeq' => $this->gameSeq,
            'game'    => $this->game,
            'gameStart' => $this->gameStart,
            'partial' => $this->partial,
            'dropped' => $this->dropped,
            'merged'  => $this->merged,
            'event'   => $this->event,
            'data'    => $this->data,
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromArray(array $row): ?self {
        return self::fromMessage($row);
    }
}
