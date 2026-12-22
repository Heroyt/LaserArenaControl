<?php

declare(strict_types=1);

namespace App\Agent\Live;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * What a screen shows of a live game (LAC-91): the stored {@see LiveGameState} read at one moment. The clock-dependent
 * parts, the remaining time and the freshness of the feed, are worked out here once so that the gate screen, the
 * operator panel and `GET /api/live/{id}` agree and the browser only draws.
 *
 * The bus carries positions, never scores: `players` and `teams` come from the last `ranking` snapshot and say who
 * stands where, not how many points they have. The result file stays the score.
 *
 * Times in the state are the console's clock, local and without a zone. They are read in the zone of `$now`, i.e. the
 * zone LAC runs in, which is the console's (the game timer of the gate makes the same assumption).
 */
final readonly class LiveGameView
{
    /** Phases a screen shows. `setup` is the loading of the game (the vests screen covers it), `idle` is nothing. */
    public const array SHOWN_PHASES = ['entry', 'playing', 'over', 'results'];
    /** A game that has not said anything for this long is no longer live (an agent that died mid-game). */
    public const int STALE_AFTER_SECONDS = 600;

    /**
     * @param list<array{vest: int, name: string, team: int, position: int|null}> $players In the order of the ranking
     * @param list<array{team: int, name: string, players: int}> $teams
     */
    public function __construct(
        public int     $systemId,
        public string  $systemType,
        public string  $run,
        public int     $gameSeq,
        public ?string $game,
        public ?string $phase,
        public bool    $ended,
        public bool    $stale,
        public ?int    $remainingSeconds,
        public ?int    $startsInSeconds,
        public ?int    $lengthSeconds,
        public int     $hits,
        public ?string $mode,
        public bool    $partial,
        public array   $players,
        public array   $teams,
        public int     $lostEvents,
        public ?string $updatedAt,
    ) {
    }

    public static function fromState(LiveGameState $state, string $systemType, DateTimeImmutable $now): self {
        $zone = $now->getTimezone();
        $start = self::parse($state->start, $zone);
        $plannedEnd = self::parse($state->plannedEnd, $zone);
        $phase = $state->phase;

        $remaining = null;
        $startsIn = null;
        if ($phase === 'playing') {
            $remaining = $plannedEnd !== null
                ? $plannedEnd->getTimestamp() - $now->getTimestamp()
                : self::remainingFromCheckpoint($state, $now);
            $remaining = $remaining === null ? null : max(0, $remaining);
        } elseif ($phase === 'over' || $phase === 'results') {
            $remaining = 0;
        } elseif ($phase === 'entry' && $start !== null) {
            $startsIn = max(0, $start->getTimestamp() - $now->getTimestamp());
        }

        $updatedAt = self::parse($state->updatedAt, new DateTimeZone('UTC'));
        $stale = $updatedAt === null || $now->getTimestamp() - $updatedAt->getTimestamp() > self::STALE_AFTER_SECONDS;

        $ranking = $state->ranking ?? [];

        return new self(
            $state->systemId,
            $systemType,
            $state->run,
            $state->gameSeq,
            $state->game,
            $phase,
            $state->ended,
            $stale,
            $remaining,
            $startsIn,
            $start !== null && $plannedEnd !== null ? max(0, $plannedEnd->getTimestamp() - $start->getTimestamp()) : null,
            $state->hits,
            is_string($ranking['mode'] ?? null) && $ranking['mode'] !== '' ? $ranking['mode'] : null,
            $state->partial,
            self::players($ranking['players'] ?? null),
            self::teams($ranking['teams'] ?? null),
            $state->lostEvents,
            $state->updatedAt,
        );
    }

    /**
     * Whether a gate screen has something to show: the game is in a phase worth showing and the feed is alive.
     * The `results` phase counts until the result file is imported and the results screen takes over.
     */
    public function isShown(): bool {
        return ! $this->stale && $this->phase !== null && in_array($this->phase, self::SHOWN_PHASES, true);
    }

    /**
     * Identifies the game on the screen: a reload of the same game keeps the screen (and its polling) as it is.
     */
    public function screenKey(): string {
        return $this->systemId . '/' . $this->run . '/' . $this->gameSeq;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array {
        return [
            'systemId'         => $this->systemId,
            'systemType'       => $this->systemType,
            'run'              => $this->run,
            'gameSeq'          => $this->gameSeq,
            'game'             => $this->game,
            'phase'            => $this->phase,
            'ended'            => $this->ended,
            'stale'            => $this->stale,
            'shown'            => $this->isShown(),
            'remainingSeconds' => $this->remainingSeconds,
            'startsInSeconds'  => $this->startsInSeconds,
            'lengthSeconds'    => $this->lengthSeconds,
            'hits'             => $this->hits,
            'mode'             => $this->mode,
            'partial'          => $this->partial,
            'players'          => $this->players,
            'teams'            => $this->teams,
            'lostEvents'       => $this->lostEvents,
            'updatedAt'        => $this->updatedAt,
        ];
    }

    /**
     * The `remaining` event of the console is a checkpoint (at 5 min and 1 min), good enough when the planned end of
     * the game is unknown.
     */
    private static function remainingFromCheckpoint(LiveGameState $state, DateTimeImmutable $now): ?int {
        if ($state->remainingSeconds === null) {
            return null;
        }
        $at = self::parse($state->remainingAt, $now->getTimezone());
        if ($at === null) {
            return null;
        }
        return $state->remainingSeconds - ($now->getTimestamp() - $at->getTimestamp());
    }

    private static function parse(?string $time, DateTimeZone $zone): ?DateTimeImmutable {
        if ($time === null || $time === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($time, $zone);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<array{vest: int, name: string, team: int, position: int|null}>
     */
    private static function players(mixed $players): array {
        if ( ! is_array($players)) {
            return [];
        }
        $result = [];
        foreach ($players as $player) {
            if ( ! is_array($player) || ! is_int($player['vest'] ?? null)) {
                continue;
            }
            $position = $player['position'] ?? null;
            $result[] = [
                'vest'     => $player['vest'],
                'name'     => is_string($player['name'] ?? null) ? $player['name'] : '',
                'team'     => is_int($player['team'] ?? null) ? $player['team'] : 0,
                'position' => is_int($position) && $position > 0 ? $position : null,
            ];
        }
        return $result;
    }

    /**
     * @return list<array{team: int, name: string, players: int}>
     */
    private static function teams(mixed $teams): array {
        if ( ! is_array($teams)) {
            return [];
        }
        $result = [];
        foreach ($teams as $team) {
            if ( ! is_array($team) || ! is_int($team['team'] ?? null)) {
                continue;
            }
            $result[] = [
                'team'    => $team['team'],
                'name'    => is_string($team['name'] ?? null) ? $team['name'] : '',
                'players' => is_int($team['players'] ?? null) ? $team['players'] : 0,
            ];
        }
        return $result;
    }
}
