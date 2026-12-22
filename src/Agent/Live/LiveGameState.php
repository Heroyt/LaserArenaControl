<?php

declare(strict_types=1);

namespace App\Agent\Live;

/**
 * What the live events say about one game of one agent run: the state the gate and operator screens draw from. It is
 * rebuilt from the events as they arrive and lives in Redis for a few hours, no longer than a game is interesting.
 *
 * Times inside it are the console's clock, local and without a zone, as the bus delivers them.
 */
final readonly class LiveGameState
{
    /** The phases the LMXlink bus state machine of the agent reports. */
    public const array PHASES = ['idle', 'setup', 'entry', 'playing', 'over', 'results'];

    /**
     * @param string|null $phase `idle`, `setup`, `entry`, `playing`, `over` or `results`
     * @param array<string, mixed>|null $ranking The last `ranking` payload (mode, players, teams)
     * @param int $lostEvents Events the agent numbered that never arrived (gaps in `seq`)
     */
    public function __construct(
        public int     $systemId,
        public string  $run,
        public int     $gameSeq,
        public ?string $game = null,
        public ?string $phase = null,
        public ?string $start = null,
        public ?string $plannedEnd = null,
        public ?int    $remainingSeconds = null,
        public ?string $remainingAt = null,
        public ?int    $scoresSeconds = null,
        public int     $hits = 0,
        public ?int    $lastHitT = null,
        public ?array  $ranking = null,
        public int     $lastSeq = 0,
        public int     $lostEvents = 0,
        public bool    $ended = false,
        public ?string $updatedAt = null,
        public ?string $gameStart = null,
        public bool    $partial = false,
    ) {
    }

    /**
     * Apply one event. The caller has made sure it is new (not a repeat) and counted the gap before it.
     */
    public function apply(LiveEvent $event, string $now, int $lost = 0): self {
        $data = $event->data;
        $state = [
            'game'          => $event->game ?? $this->game,
            'phase'         => $this->phase,
            'start'         => $this->start,
            'plannedEnd'    => $this->plannedEnd,
            'remainingSeconds' => $this->remainingSeconds,
            'remainingAt'   => $this->remainingAt,
            'scoresSeconds' => $this->scoresSeconds,
            'hits'          => $this->hits,
            'lastHitT'      => $this->lastHitT,
            'ranking'       => $this->ranking,
            'ended'         => $this->ended,
        ];

        switch ($event->event) {
            case 'phase':
                $phase = $data['phase'] ?? null;
                if ( ! is_string($phase) || ! in_array($phase, self::PHASES, true)) {
                    // Not a phase of the console: the event says nothing about this game, it keeps its phase and its end.
                    break;
                }
                $state['phase'] = $phase;
                $state['start'] = is_string($data['start'] ?? null) ? $data['start'] : $this->start;
                $state['plannedEnd'] = is_string($data['plannedEnd'] ?? null) ? $data['plannedEnd'] : $this->plannedEnd;
                // A new game begins in `setup`: a repeated phase of an old one must not revive it.
                $state['ended'] = in_array($phase, ['results', 'idle'], true);
                break;
            case 'remaining':
                if (is_int($data['seconds'] ?? null)) {
                    $state['remainingSeconds'] = $data['seconds'];
                    $state['remainingAt'] = is_string($data['at'] ?? null) ? $data['at'] : $event->at;
                }
                break;
            case 'hit':
                $state['hits'] = $this->hits + 1;
                $state['lastHitT'] = is_int($data['t'] ?? null) ? $data['t'] : $this->lastHitT;
                break;
            case 'ranking':
                $ranking = $data['ranking'] ?? null;
                $state['ranking'] = is_array($ranking) ? $ranking : $this->ranking;
                break;
            case 'scores':
                $state['scoresSeconds'] = is_int($data['seconds'] ?? null) ? $data['seconds'] : $this->scoresSeconds;
                break;
            default:
                // `peers` belongs to the system, `podHit` and `card` have no screen yet.
                break;
        }

        return new self(
            $this->systemId,
            $this->run,
            $this->gameSeq,
            $state['game'],
            $state['phase'],
            $state['start'],
            $state['plannedEnd'],
            $state['remainingSeconds'],
            $state['remainingAt'],
            $state['scoresSeconds'],
            $state['hits'],
            $state['lastHitT'],
            $state['ranking'],
            max($this->lastSeq, $event->seq),
            $this->lostEvents + $lost,
            $state['ended'],
            $now,
            $event->gameStart ?? $this->gameStart,
            $this->partial || $event->partial,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array {
        return [
            'systemId'         => $this->systemId,
            'run'              => $this->run,
            'gameSeq'          => $this->gameSeq,
            'game'             => $this->game,
            'phase'            => $this->phase,
            'start'            => $this->start,
            'plannedEnd'       => $this->plannedEnd,
            'remainingSeconds' => $this->remainingSeconds,
            'remainingAt'      => $this->remainingAt,
            'scoresSeconds'    => $this->scoresSeconds,
            'hits'             => $this->hits,
            'lastHitT'         => $this->lastHitT,
            'ranking'          => $this->ranking,
            'lastSeq'          => $this->lastSeq,
            'lostEvents'       => $this->lostEvents,
            'ended'            => $this->ended,
            'updatedAt'        => $this->updatedAt,
            'gameStart'        => $this->gameStart,
            'partial'          => $this->partial,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self {
        return new self(
            (int) ($data['systemId'] ?? 0),
            (string) ($data['run'] ?? ''),
            (int) ($data['gameSeq'] ?? 0),
            is_string($data['game'] ?? null) ? $data['game'] : null,
            is_string($data['phase'] ?? null) ? $data['phase'] : null,
            is_string($data['start'] ?? null) ? $data['start'] : null,
            is_string($data['plannedEnd'] ?? null) ? $data['plannedEnd'] : null,
            is_int($data['remainingSeconds'] ?? null) ? $data['remainingSeconds'] : null,
            is_string($data['remainingAt'] ?? null) ? $data['remainingAt'] : null,
            is_int($data['scoresSeconds'] ?? null) ? $data['scoresSeconds'] : null,
            (int) ($data['hits'] ?? 0),
            is_int($data['lastHitT'] ?? null) ? $data['lastHitT'] : null,
            is_array($data['ranking'] ?? null) ? $data['ranking'] : null,
            (int) ($data['lastSeq'] ?? 0),
            (int) ($data['lostEvents'] ?? 0),
            (bool) ($data['ended'] ?? false),
            is_string($data['updatedAt'] ?? null) ? $data['updatedAt'] : null,
            is_string($data['gameStart'] ?? null) ? $data['gameStart'] : null,
            (bool) ($data['partial'] ?? false),
        );
    }
}
