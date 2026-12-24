<?php

declare(strict_types=1);

namespace App\Agent\Timeline;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use Lsr\LgDomain\Exception\InvalidTimeline;
use Lsr\LgDomain\Timeline\ChangeEvent;
use Lsr\LgDomain\Timeline\ChangeReason;
use Lsr\LgDomain\Timeline\EventType;
use Lsr\LgDomain\Timeline\GameEvent;
use Lsr\LgDomain\Timeline\GamePhase;
use Lsr\LgDomain\Timeline\HitEvent;
use Lsr\LgDomain\Timeline\PackStatus;
use Lsr\LgDomain\Timeline\PhaseEvent;

/**
 * Which kept events are of a game, and what its timeline holds (src/Agent/README.md).
 *
 * Three clocks meet here: the agent's observation (UTC, ms), the console's own times (local, mostly without a zone, whole
 * seconds) and the start in the result file (local). The observation is the time of an event. A console time only says
 * how long before the observation the event was, modulo a quarter of an hour, so no zone setting, midnight or change of
 * summer time can move anything.
 */
final class TimelineBuilder
{
    /** A console time this long before the observation means the event was told late, and its own time counts. */
    public const int TOLD_LATE_MS = 2000;
    /** How far the start of the feed may be from the start of the result file: the file holds the planned second. */
    public const int SAME_START_MS = 5000;
    /** Events of a game of the feed with no start must lie in the played time, with this much before and after. */
    private const int BEFORE_START_MS = 60_000;
    private const int AFTER_END_MS = 600_000;
    /** Every time zone is a whole number of quarters of an hour from UTC. */
    private const int QUARTER_MS = 900_000;
    /** A pickup is named by the console's "on" row when that follows the pod's command within this time. */
    private const int NAMED_WITHIN_MS = 6000;
    private const array POWER_CODES = ['spy' => 1, 'stealth' => 2, 'blast' => 3, 'shield' => 4];

    /**
     * Whether the events of one game of the feed are of the game with this start and end: the console started them at the
     * same time. A game of the feed without a start (the agent joined while it was played) matches only when all its events
     * lie inside the played time.
     *
     * @param list<KeptEvent> $events Of one game of the feed, in the order sent
     */
    public static function isOf(array $events, DateTimeInterface $start, ?DateTimeInterface $end): bool {
        $began = null;
        foreach ($events as $event) {
            $began = $event->gameStart ?? $began;
        }
        $wallStart = self::wallMs($start->format('Y-m-d\TH:i:s'));
        if ($began !== null) {
            $wall = self::wallMs($began);

            return $wall !== null && abs($wall - $wallStart) <= self::SAME_START_MS;
        }
        if ($end === null || $events === []) {
            return false;
        }
        $zero = self::zeroMs($events, $start);
        $last = $zero + self::wallMs($end->format('Y-m-d\TH:i:s')) - $wallStart;
        foreach ($events as $event) {
            $observed = self::observedMs($event);
            if ($observed < $zero - self::BEFORE_START_MS || $observed > $last + self::AFTER_END_MS) {
                return false;
            }
        }

        return true;
    }

    /**
     * The events of the game, numbered in the order they happened. What the feed sent wrong is left out.
     *
     * @param list<KeptEvent> $events
     * @return list<GameEvent>
     */
    public static function build(array $events, DateTimeInterface $start): array {
        if ($events === []) {
            return [];
        }
        $zero = self::zeroMs($events, $start);
        $wallStart = self::wallMs($start->format('Y-m-d\TH:i:s'));
        /** @var list<array{int, int, int, callable(int): GameEvent}> $made */
        $made = [];
        $pods = [];
        $named = self::namedPickups($events);
        $firstHits = self::firstHits($events);
        foreach ($events as $event) {
            $observed = self::observedMs($event);
            $time = self::happenedMs($event, $observed) - $zero;
            $data = $event->data;
            $make = static function (callable $create) use (&$made, $time, $observed, $event): void {
                $made[] = [$time, $observed, $event->seq, static fn (int $seq): GameEvent => $create($seq, $time)];
            };
            switch ($event->event) {
                case 'phase':
                    $phase = GamePhase::tryFrom(self::text($data['phase'] ?? null) ?? '');
                    if ($phase !== null) {
                        $reason = self::text($data['reason'] ?? null);
                        $plannedEnd = self::wallMs(self::text($data['plannedEnd'] ?? null));
                        $make(static fn (int $seq, int $t): GameEvent => new PhaseEvent($seq, $t, $phase, $reason, $plannedEnd === null ? null : $plannedEnd - $wallStart));
                    }
                    break;
                case 'hit':
                    $hit = self::hit($data);
                    if ($hit !== null) {
                        $make($hit);
                    }
                    break;
                case 'power':
                    $power = self::power($data);
                    if ($power !== null && ! self::isNamedAlready($data, $time + $zero, $named)) {
                        $make($power);
                    }
                    break;
                case 'noShots':
                    // The console's "fired no shots yet": a drop-out only from a pack that had already hit somebody
                    $vest = $data['vest'] ?? null;
                    if (is_int($vest) && ($firstHits[$vest] ?? PHP_INT_MAX) <= $time + $zero) {
                        $extras = ($data['afterEnd'] ?? false) === true ? ['afterEnd' => true] : null;
                        $make(static fn (int $seq, int $t): GameEvent => new ChangeEvent($seq, $t, EventType::Status, $vest, code: PackStatus::NoShotsYet->value, data: $extras));
                    }
                    break;
                case 'lives':
                    $make(self::lives($data));
                    break;
                case 'pods':
                    // Told once a game; told again (the agent restarted) it says the same minipods
                    foreach (is_array($data['pods'] ?? null) ? $data['pods'] : [] as $pod) {
                        $unit = is_array($pod) ? ($pod['unit'] ?? null) : null;
                        if (is_array($pod) && is_int($unit) && ! isset($pods[$unit])) {
                            $pods[$unit] = true;
                            unset($pod['unit']);
                            $make(static fn (int $seq, int $t): GameEvent => new ChangeEvent($seq, $t, EventType::Pod, code: $unit, data: $pod));
                        }
                    }
                    break;
            }
        }
        // By time; what happened in the same millisecond, in the order it was seen and sent
        usort($made, static fn (array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
        $timeline = [];
        $seq = 1;
        foreach ($made as [, , , $create]) {
            try {
                $timeline[] = $create($seq);
                ++$seq;
            } catch (InvalidTimeline) {
                // A number the table cannot hold, or an event without what its type needs
            }
        }

        return $timeline;
    }

    /**
     * A hit told after the game says nothing about when it happened and does not count.
     *
     * @param list<KeptEvent> $events
     * @return array<int, int> When every pack first hit another, by vest
     */
    private static function firstHits(array $events): array {
        $first = [];
        foreach ($events as $event) {
            $shooter = $event->data['shooter'] ?? null;
            $target = $event->data['target'] ?? null;
            if ($event->event === 'hit' && is_int($shooter) && is_int($target) && $target < HitEvent::FIRST_UNIT && ($event->data['late'] ?? false) !== true) {
                $first[$shooter] = min($first[$shooter] ?? PHP_INT_MAX, self::happenedMs($event, self::observedMs($event)));
            }
        }

        return $first;
    }

    /**
     * @param list<KeptEvent> $events
     * @return array<int, list<int>> When every pack picked up a power the console named, by vest
     */
    private static function namedPickups(array $events): array {
        $named = [];
        foreach ($events as $event) {
            $vest = $event->data['vest'] ?? null;
            if ($event->event === 'power' && is_int($vest) && ($event->data['on'] ?? null) === true && ($event->data['power'] ?? null) !== 'unknown') {
                $named[$vest][] = self::happenedMs($event, self::observedMs($event));
            }
        }

        return $named;
    }

    /**
     * One pickup is one event. The agent may still send an `unknown` for a pickup the console also named (it read the
     * name before the pod's command, or the name came just after it stopped waiting).
     *
     * @param array<array-key,mixed> $data
     * @param array<int, list<int>> $named
     */
    private static function isNamedAlready(array $data, int $happened, array $named): bool {
        if (($data['power'] ?? null) !== 'unknown' || ($data['on'] ?? null) !== true || ! is_int($data['vest'] ?? null)) {
            return false;
        }

        return array_any($named[$data['vest']] ?? [], static fn (int $at): bool => $at - $happened > -1000 && $at - $happened <= self::NAMED_WITHIN_MS);
    }

    /**
     * The UTC instant of the start of the game: the start in the result file is local, and the event observed nearest to
     * it says how local time differed from UTC then.
     *
     * @param list<KeptEvent> $events
     */
    private static function zeroMs(array $events, DateTimeInterface $start): int {
        $wall = self::wallMs($start->format('Y-m-d\TH:i:s'));
        $zero = null;
        $distance = PHP_INT_MAX;
        foreach ($events as $event) {
            $told = self::wallMs(self::text($event->data['at'] ?? null));
            if ($told === null) {
                continue;
            }
            $observed = self::observedMs($event);
            $candidate = $wall - (int) round(($told - $observed) / self::QUARTER_MS) * self::QUARTER_MS;
            if (abs($observed - $candidate) < $distance) {
                $distance = abs($observed - $candidate);
                $zero = $candidate;
            }
        }

        // No event says the console's time: LAC's own zone is the arena's
        return $zero ?? $start->getTimestamp() * 1000;
    }

    private static function observedMs(KeptEvent $event): int {
        $observed = $event->receivedAt;
        if ($event->at !== null) {
            try {
                $observed = new DateTimeImmutable($event->at);
            } catch (Exception) {
                // Not a time: when it arrived
            }
        }

        return (int) $observed->format('Uv');
    }

    private static function happenedMs(KeptEvent $event, int $observed): int {
        $told = self::wallMs(self::text($event->data['at'] ?? null));
        if ($told === null) {
            return $observed;
        }
        $lag = $told - $observed;
        $lag -= (int) round($lag / self::QUARTER_MS) * self::QUARTER_MS;

        return $lag < -self::TOLD_LATE_MS ? $observed + $lag : $observed;
    }

    /** The digits of a date and time, as if they were UTC; a zone is ignored. */
    private static function wallMs(?string $time): ?int {
        if ($time === null || preg_match('/^(\d{4}-\d\d-\d\d)[T ](\d\d:\d\d:\d\d)(\.\d{1,6})?/', $time, $match) !== 1) {
            return null;
        }
        $wall = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $match[1] . ' ' . $match[2] . ($match[3] ?? '.0'), new DateTimeZone('UTC'));

        return $wall === false ? null : (int) $wall->format('Uv');
    }

    /**
     * A hit between packs or on a mine is a `hit`; a mine that hits a pack is a `podHit` of the pack.
     *
     * @param array<array-key,mixed> $data
     * @return (callable(int, int): GameEvent)|null
     */
    private static function hit(array $data): ?callable {
        $shooter = $data['shooter'] ?? null;
        $target = $data['target'] ?? null;
        if ( ! is_int($shooter) || ! is_int($target)) {
            return null;
        }
        $special = is_int($data['special'] ?? null) ? $data['special'] : 0;
        $late = ($data['late'] ?? false) === true;
        if ($shooter >= HitEvent::FIRST_UNIT && $target < HitEvent::FIRST_UNIT) {
            return static fn (int $seq, int $t): GameEvent => new ChangeEvent($seq, $t, EventType::PodHit, $target, code: $shooter, data: $late ? ['late' => true] : null);
        }

        return static fn (int $seq, int $t): GameEvent => new HitEvent($seq, $t, $shooter, $target, $special, $late);
    }

    /**
     * @param array<array-key,mixed> $data
     * @return (callable(int, int): GameEvent)|null
     */
    private static function power(array $data): ?callable {
        $vest = $data['vest'] ?? null;
        $name = self::text($data['power'] ?? null);
        $on = $data['on'] ?? null;
        if ( ! is_int($vest) || $name === null || ! is_bool($on)) {
            return null;
        }
        $extras = ['power' => mb_substr($name, 0, 40)];
        if (is_int($data['pod'] ?? null)) {
            $extras['pod'] = $data['pod'];
        }
        foreach (['stray', 'unconfirmed'] as $flag) {
            if (($data[$flag] ?? false) === true) {
                $extras[$flag] = true;
            }
        }

        return static fn (int $seq, int $t): GameEvent => new ChangeEvent($seq, $t, EventType::Power, $vest, value: $on ? 1 : -1, code: self::POWER_CODES[$name] ?? 0, data: $extras);
    }

    /**
     * Lives taken from a pack or a whole team (how many only when the pod's profile says), or what a pack says is left.
     *
     * @param array<array-key,mixed> $data
     * @return callable(int, int): GameEvent
     */
    private static function lives(array $data): callable {
        $vest = is_int($data['vest'] ?? null) ? $data['vest'] : null;
        $taken = is_int($data['taken'] ?? null) ? -$data['taken'] : null;
        $extras = [];
        foreach (['team', 'left', 'pod'] as $key) {
            if (is_int($data[$key] ?? null)) {
                $extras[$key] = $data[$key];
            }
        }
        if (($data['stray'] ?? false) === true) {
            $extras['stray'] = true;
        }
        $reason = isset($extras['pod']) ? ChangeReason::Pod->value : null;

        return static fn (int $seq, int $t): GameEvent => new ChangeEvent($seq, $t, EventType::Lives, $vest, value: $taken, code: $reason, data: $extras === [] ? null : $extras);
    }

    private static function text(mixed $value): ?string {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
