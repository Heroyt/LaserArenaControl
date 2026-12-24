<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\Timeline\KeptEvent;
use App\Agent\Timeline\TimelineBuilder;
use DateTimeImmutable;
use DateTimeZone;
use Lsr\LgDomain\Timeline\GameEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * How kept live events become the timeline of a game: the time of an event from the three clocks, which game of the feed
 * is which, and what each event becomes.
 */
final class TimelineBuilderTest extends TestCase
{
    /** The start the result file holds: local, the planned second */
    private const string START = '2026-12-23 23:59:00';

    /**
     * @return iterable<string, array{string, list<array{string, array<string, mixed>}>, list<int>}>
     *     The start of the result file, the events as the agent observed them (UTC) with their data, and `t_ms` of each
     */
    public static function clocks(): iterable {
        yield 'winter, and over midnight' => [
            '2026-12-23 23:59:00',
            [
                ['2026-12-23T22:59:00.700Z', ['at' => '2026-12-23T23:59:00']],
                ['2026-12-23T23:00:30.250Z', ['at' => '2026-12-24T00:00:29']],
            ],
            [700, 90250],
        ];
        yield 'the change to winter time during the game' => [
            // 02:59:30 CEST is 00:59:30 UTC; a minute later the console says 02:00:30
            '2026-10-25 02:59:30',
            [
                ['2026-10-25T00:59:30.400Z', ['at' => '2026-10-25T02:59:30']],
                ['2026-10-25T01:00:30.400Z', ['at' => '2026-10-25T02:00:30']],
            ],
            [400, 60400],
        ];
        yield 'the change to summer time during the game' => [
            '2026-03-29 01:59:50',
            [
                ['2026-03-29T00:59:50.100Z', ['at' => '2026-03-29T01:59:50']],
                ['2026-03-29T01:00:10.100Z', ['at' => '2026-03-29T03:00:10']],
            ],
            [100, 20100],
        ];
        yield 'loaded before the change, played after it' => [
            '2026-10-25 02:00:10',
            [
                ['2026-10-25T00:59:50.000Z', ['at' => '2026-10-25T02:59:50']],
                ['2026-10-25T01:00:10.300Z', ['at' => '2026-10-25T02:00:10']],
            ],
            [-20000, 300],
        ];
        yield 'a time the console zoned wrong in the repeated hour' => [
            '2026-10-25 02:10:00',
            [
                ['2026-10-25T01:10:00.500Z', ['at' => '2026-10-25T02:10:00']],
                ['2026-10-25T01:11:00.000Z', ['at' => '2026-10-25T02:11:00+02:00']],
            ],
            [500, 60000],
        ];
        yield 'a power told late has the time of the pickup' => [
            '2026-12-23 23:00:00',
            [
                ['2026-12-23T22:00:00.000Z', ['at' => '2026-12-23T23:00:00']],
                ['2026-12-23T22:05:07.900Z', ['at' => '2026-12-23T23:05:01+01:00']],
            ],
            [0, 301000],
        ];
        yield 'a time of the console that only lacks the fraction of the second' => [
            '2026-12-23 23:00:00',
            [['2026-12-23T22:05:01.900Z', ['at' => '2026-12-23T23:05:01+01:00']]],
            [301900],
        ];
    }

    /**
     * @param list<array{string, array<string, mixed>}> $seen
     * @param list<int> $times
     */
    #[Test]
    #[DataProvider('clocks')]
    public function the_time_of_an_event_is_from_the_start_of_the_game(string $start, array $seen, array $times): void {
        $events = [];
        foreach ($seen as $index => [$at, $data]) {
            $events[] = self::event($index + 1, 'hit', $data + ['shooter' => 3, 'target' => 5], $at);
        }

        self::assertSame($times, array_column(self::rows($events, $start), 't'));
    }

    #[Test]
    public function each_event_becomes_its_row(): void {
        $events = [
            self::event(1, 'phase', ['phase' => 'playing', 'plannedEnd' => '2026-12-24T00:09:00']),
            self::event(2, 'hit', ['shooter' => 3, 'target' => 5, 'special' => 2]),
            // On a mine, and by a mine
            self::event(3, 'hit', ['shooter' => 3, 'target' => 59]),
            self::event(4, 'hit', ['shooter' => 59, 'target' => 5]),
            self::event(5, 'hit', ['shooter' => 5, 'target' => 3, 'late' => true]),
            self::event(6, 'power', ['vest' => 3, 'power' => 'shield', 'on' => true, 'pod' => 58]),
            self::event(7, 'power', ['vest' => 5, 'power' => 'unknown', 'on' => false, 'stray' => true, 'unconfirmed' => true]),
            self::event(8, 'lives', ['team' => 0, 'taken' => 100, 'pod' => 58]),
            self::event(9, 'lives', ['vest' => 5, 'left' => 897, 'stray' => true]),
            self::event(10, 'pods', ['pods' => [['unit' => 58, 'name' => 'Mine', 'hits' => 3, 'powers' => [['power' => 'spy', 'seconds' => 30]]]]]),
            // Told again after a restart of the agent: the same minipod
            self::event(11, 'pods', ['pods' => [['unit' => 58, 'name' => 'Mine', 'hits' => 3, 'powers' => []]]]),
        ];

        $rows = array_map(
            static fn (array $row): array => [$row['type'], $row['vest'], $row['target'], $row['value'], $row['code'], $row['data']],
            self::rows($events),
        );

        self::assertSame(
            [
                ['phase', null, null, null, null, ['phase' => 'playing', 'plannedEnd' => 600000]],
                ['hit', 3, 5, null, 2, null],
                ['hit', 3, 59, null, null, null],
                ['podHit', 5, null, null, 59, null],
                ['hit', 5, 3, null, null, ['late' => true]],
                ['power', 3, null, 1, 4, ['power' => 'shield', 'pod' => 58]],
                ['power', 5, null, -1, 0, ['power' => 'unknown', 'stray' => true, 'unconfirmed' => true]],
                ['lives', null, null, -100, 3, ['team' => 0, 'pod' => 58]],
                ['lives', 5, null, null, null, ['left' => 897, 'stray' => true]],
                ['pod', null, null, null, 58, ['name' => 'Mine', 'hits' => 3, 'powers' => [['power' => 'spy', 'seconds' => 30]]]],
            ],
            $rows,
        );
    }

    #[Test]
    public function a_pack_that_had_hit_somebody_and_says_no_shots_yet_dropped_out(): void {
        $rows = self::rows([
            self::event(1, 'noShots', ['vest' => 3]),
            self::event(2, 'hit', ['shooter' => 3, 'target' => 5]),
            self::event(3, 'noShots', ['vest' => 3]),
            // Never hit anybody: the usual row of a pack that has not fired
            self::event(4, 'noShots', ['vest' => 5]),
            self::event(5, 'noShots', ['vest' => 3, 'afterEnd' => true]),
        ]);

        self::assertSame(
            [['hit', 3, null, null], ['status', 3, 11, null], ['status', 3, 11, ['afterEnd' => true]]],
            array_map(static fn (array $row): array => [$row['type'], $row['vest'], $row['code'], $row['data']], $rows),
        );
    }

    #[Test]
    public function an_unknown_power_of_a_pickup_the_console_named_is_the_same_pickup(): void {
        $power = static fn (int $seq, int $vest, string $name, string $at, string $seen): KeptEvent => self::event($seq, 'power', ['vest' => $vest, 'power' => $name, 'on' => true, 'at' => '2026-12-24T00:' . $at . '+01:00'], '2026-12-23T23:' . $seen . '.000Z');

        $rows = self::rows([
            // Named five seconds after the command
            $power(1, 10, 'unknown', '01:00', '01:07'),
            $power(2, 10, 'spy', '01:05', '01:05'),
            // Named in the same second, the command told minutes later
            $power(3, 12, 'shield', '02:00', '02:00'),
            $power(4, 12, 'unknown', '02:00', '08:00'),
            // Its own pickup
            $power(5, 12, 'unknown', '03:00', '03:07'),
        ]);

        self::assertSame([[10, 'spy'], [12, 'shield'], [12, 'unknown']], array_map(static fn (array $row): array => [$row['vest'], $row['data']['power']], $rows));
    }

    #[Test]
    public function events_are_numbered_in_the_order_they_happened_and_broken_ones_left_out(): void {
        $events = [
            self::event(1, 'hit', ['shooter' => 3, 'target' => 5], '2026-12-23T22:59:10.000Z'),
            self::event(2, 'hit', ['shooter' => 'x', 'target' => 5], '2026-12-23T22:59:11.000Z'),
            self::event(3, 'hit', ['shooter' => 3, 'target' => 70000], '2026-12-23T22:59:12.000Z'),
            // Picked up before the first hit, told after it
            self::event(4, 'power', ['vest' => 3, 'power' => 'spy', 'on' => true, 'at' => '2026-12-23T23:59:05+01:00'], '2026-12-23T22:59:12.500Z'),
            self::event(5, 'card', ['vest' => 3], '2026-12-23T22:59:13.000Z'),
        ];

        self::assertSame(
            [[1, 'power', 5000], [2, 'hit', 10000]],
            array_map(static fn (array $row): array => [$row['seq'], $row['type'], $row['t']], self::rows($events)),
        );
    }

    #[Test]
    public function a_game_of_the_feed_is_the_game_that_started_with_it(): void {
        $start = new DateTimeImmutable(self::START);
        $end = new DateTimeImmutable('2026-12-24 00:09:00');
        $started = static fn (?string $gameStart): array => [self::event(1, 'hit', [], gameStart: $gameStart)];

        // The console starts a second after the planned second the result file holds
        self::assertTrue(TimelineBuilder::isOf($started('2026-12-23T23:59:01'), $start, $end));
        self::assertFalse(TimelineBuilder::isOf($started('2026-12-23T23:58:30'), $start, $end));
        // The same number of the game, a day before
        self::assertFalse(TimelineBuilder::isOf($started('2026-12-22T23:59:01'), $start, $end));
        // The start is what the console said last: the loading said the planned one
        self::assertTrue(TimelineBuilder::isOf(
            [self::event(1, 'phase', [], gameStart: '2026-12-23T23:30:00'), self::event(2, 'hit', [], gameStart: '2026-12-23T23:59:00')],
            $start,
            $end,
        ));
    }

    #[Test]
    public function a_game_of_the_feed_without_a_start_must_lie_in_the_played_time(): void {
        $start = new DateTimeImmutable(self::START);
        $end = new DateTimeImmutable('2026-12-24 00:09:00');
        $hit = static fn (int $seq, string $at, string $told): KeptEvent => self::event($seq, 'hit', ['at' => $told], $at, gameStart: null);

        $joined = [$hit(1, '2026-12-23T23:03:00.000Z', '2026-12-24T00:03:00'), $hit(2, '2026-12-23T23:05:00.000Z', '2026-12-24T00:05:00')];
        self::assertTrue(TimelineBuilder::isOf($joined, $start, $end));
        self::assertFalse(TimelineBuilder::isOf($joined, $start, null));
        self::assertFalse(TimelineBuilder::isOf([...$joined, $hit(3, '2026-12-23T23:40:00.000Z', '2026-12-24T00:40:00')], $start, $end));
        self::assertFalse(TimelineBuilder::isOf([$hit(1, '2026-12-23T21:00:00.000Z', '2026-12-23T22:00:00')], $start, $end));
    }

    /**
     * @param list<KeptEvent> $events
     * @return list<array<string, mixed>>
     */
    private static function rows(array $events, string $start = self::START): array {
        return array_map(
            static fn (GameEvent $event): array => $event->toRow(),
            TimelineBuilder::build($events, new DateTimeImmutable($start, new DateTimeZone('Europe/Prague'))),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function event(int $seq, string $event, array $data, ?string $at = null, ?string $gameStart = '2026-12-23T23:59:01'): KeptEvent {
        // A second apart from the start of START, in winter time
        $at ??= (new DateTimeImmutable('2026-12-23T22:59:00Z'))->modify('+' . $seq . ' seconds')->format('Y-m-d\TH:i:s.v\Z');
        $data += ['at' => (new DateTimeImmutable($at))->setTimezone(new DateTimeZone('Europe/Prague'))->format('Y-m-d\TH:i:s')];

        return new KeptEvent(1, 'run', 1, $seq, $event, $at, new DateTimeImmutable($at), '0690', $gameStart, $data);
    }
}
