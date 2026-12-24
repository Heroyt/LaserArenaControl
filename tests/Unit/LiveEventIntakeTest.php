<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveEventIntake;
use App\Agent\Live\LiveEventPublisher;
use App\Agent\Live\LiveUpdate;
use App\Services\EventService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Tests\Support\Agent\FixedLiveRules;
use Tests\Support\Agent\InMemoryLiveStateStore;
use Tests\Support\InProcessLiveEventPublisher;

final class LiveEventIntakeTest extends TestCase
{
    private const int SYSTEM = 3;
    private const string RUN = '6f1c';

    private InMemoryLiveStateStore $store;
    private InProcessLiveEventPublisher $publisher;
    private LiveEventIntake $intake;
    /** @var list<LiveUpdate> */
    private array $published = [];

    protected function setUp(): void {
        $this->store = new InMemoryLiveStateStore();
        $this->publisher = new InProcessLiveEventPublisher();
        $this->publisher->listen(function (LiveUpdate $update): void {
            $this->published[] = $update;
        });
        $this->intake = new LiveEventIntake($this->store, $this->publisher, new MockClock('2026-12-22 18:00:00'), new LockFactory(new InMemoryStore()));
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function event(int $seq, string $event, array $data = [], ?int $gameSeq = 1, ?string $game = '0259.game'): LiveEvent {
        return new LiveEvent($seq, $event, $data, '2026-12-22T17:00:00.000Z', $gameSeq, $game);
    }

    private static function hit(int $seq, int $t, int $gameSeq = 1): LiveEvent {
        return self::event($seq, 'hit', ['t' => $t, 'shooter' => 3, 'target' => 5, 'targetTeam' => 1], $gameSeq);
    }

    #[Test]
    public function the_gates_are_told_once_when_a_game_starts_to_be_played(): void {
        $events = $this->createMock(EventService::class);
        $events->expects(self::once())->method('trigger')->with('gate-reload', self::anything())->willReturn(true);
        $intake = new LiveEventIntake(
            $this->store,
            new InProcessLiveEventPublisher(),
            new MockClock('2026-12-22 19:00:00', 'Europe/Prague'),
            new LockFactory(new InMemoryStore()),
            events: $events,
        );

        foreach (['setup', 'entry', 'playing', 'playing', 'over', 'idle'] as $seq => $phase) {
            $intake->accept(self::SYSTEM, self::RUN, [new LiveEvent($seq + 1, 'phase', ['phase' => $phase], null, 1, '0259.game')]);
        }
    }

    #[Test]
    public function the_events_of_a_game_build_its_state(): void {
        $accepted = $this->intake->accept(self::SYSTEM, self::RUN, [
            self::event(1, 'phase', ['phase' => 'playing', 'start' => '2026-12-22T19:00:00', 'plannedEnd' => '2026-12-22T19:15:00']),
            self::hit(2, 5),
            self::hit(3, 9),
            self::event(4, 'remaining', ['seconds' => 300, 'at' => '2026-12-22T19:10:00']),
            self::event(5, 'ranking', ['ranking' => ['mode' => '3-team-csgo', 'players' => [['vest' => 1, 'name' => 'Jana', 'position' => 1]], 'teams' => []]]),
            self::event(6, 'scores', ['seconds' => 40]),
        ]);

        self::assertSame(6, $accepted);
        $game = $this->store->game(self::SYSTEM, self::RUN, 1);
        self::assertNotNull($game);
        self::assertSame('0259.game', $game->game);
        self::assertSame('playing', $game->phase);
        self::assertSame('2026-12-22T19:15:00', $game->plannedEnd);
        self::assertSame(2, $game->hits);
        self::assertSame(9, $game->lastHitT);
        self::assertSame(300, $game->remainingSeconds);
        self::assertSame(40, $game->scoresSeconds);
        self::assertSame('Jana', $game->ranking['players'][0]['name'] ?? null);
        self::assertSame(6, $game->lastSeq);
        self::assertFalse($game->ended);
        self::assertSame(1, $this->store->system(self::SYSTEM)?->currentGameSeq);
    }

    #[Test]
    public function a_batch_the_agent_sends_again_is_not_applied_twice(): void {
        $batch = [self::hit(1, 5), self::hit(2, 9)];
        $this->intake->accept(self::SYSTEM, self::RUN, $batch);
        $published = count($this->published);

        $again = $this->intake->accept(self::SYSTEM, self::RUN, [...$batch, self::hit(3, 12)]);

        self::assertSame(1, $again);
        self::assertSame(3, $this->store->game(self::SYSTEM, self::RUN, 1)?->hits);
        self::assertSame($published + 1, count($this->published));
        self::assertCount(3, $this->store->rings[self::SYSTEM . '/' . self::RUN . '/1']);
    }

    #[Test]
    public function a_gap_in_seq_counts_the_lost_events(): void {
        $this->intake->accept(self::SYSTEM, self::RUN, [self::hit(1, 1), self::hit(2, 2), self::hit(5, 5), self::hit(6, 6)]);

        self::assertSame(2, $this->store->system(self::SYSTEM)?->lostEvents);
        self::assertSame(2, $this->store->game(self::SYSTEM, self::RUN, 1)?->lostEvents);
        self::assertSame(6, $this->store->system(self::SYSTEM)?->lastSeq);
    }

    #[Test]
    public function the_first_event_la_c_sees_of_a_run_is_not_a_gap(): void {
        $this->intake->accept(self::SYSTEM, self::RUN, [self::hit(41, 1), self::hit(42, 2)]);

        self::assertSame(0, $this->store->system(self::SYSTEM)?->lostEvents);
    }

    #[Test]
    public function a_new_run_of_the_agent_numbers_from_one_again(): void {
        $this->intake->accept(self::SYSTEM, 'old-run', [self::hit(1, 1), self::hit(2, 2), self::hit(3, 3)]);

        $accepted = $this->intake->accept(self::SYSTEM, 'new-run', [self::hit(1, 1)]);

        self::assertSame(1, $accepted);
        self::assertSame(0, $this->store->system(self::SYSTEM)?->lostEvents);
        self::assertSame('new-run', $this->store->system(self::SYSTEM)?->run);
        self::assertSame(3, $this->store->game(self::SYSTEM, 'old-run', 1)?->hits, 'the old run keeps its game for its time to live');
        self::assertSame(1, $this->store->game(self::SYSTEM, 'new-run', 1)?->hits);
    }

    #[Test]
    public function a_newer_game_becomes_current_and_a_late_event_of_an_older_one_does_not(): void {
        $this->intake->accept(self::SYSTEM, self::RUN, [
            self::event(1, 'phase', ['phase' => 'playing'], 1),
            self::event(2, 'phase', ['phase' => 'setup'], 2, '0260.game'),
            self::hit(3, 99, 1),
        ]);

        self::assertSame(2, $this->store->system(self::SYSTEM)?->currentGameSeq);
        self::assertSame(1, $this->store->game(self::SYSTEM, self::RUN, 1)?->hits);
        self::assertSame('setup', $this->store->game(self::SYSTEM, self::RUN, 2)?->phase);
    }

    #[Test]
    public function the_results_phase_ends_a_game_and_a_new_game_starts_open(): void {
        $this->intake->accept(self::SYSTEM, self::RUN, [self::event(1, 'phase', ['phase' => 'results'])]);
        self::assertTrue($this->store->game(self::SYSTEM, self::RUN, 1)?->ended);

        $this->intake->accept(self::SYSTEM, self::RUN, [self::event(2, 'phase', ['phase' => 'setup'], 2)]);
        self::assertFalse($this->store->game(self::SYSTEM, self::RUN, 2)?->ended);
    }

    #[Test]
    public function an_event_without_a_game_goes_to_the_current_one_and_without_any_it_is_dropped_but_counted(): void {
        $this->intake->accept(self::SYSTEM, self::RUN, [self::event(1, 'remaining', ['seconds' => 60], null, null)]);
        self::assertSame([], $this->store->games);
        self::assertSame(1, $this->store->system(self::SYSTEM)?->lastSeq);

        $this->intake->accept(self::SYSTEM, self::RUN, [
            self::event(2, 'phase', ['phase' => 'playing'], 4),
            self::event(3, 'remaining', ['seconds' => 60], null, null),
        ]);
        self::assertSame(60, $this->store->game(self::SYSTEM, self::RUN, 4)?->remainingSeconds);
    }

    #[Test]
    public function peers_belong_to_the_system_and_a_ranking_is_not_kept_in_the_event_list(): void {
        $this->intake->accept(self::SYSTEM, self::RUN, [
            self::event(1, 'peers', ['peers' => ['LMXCONSOLE', 'LMXSCORES']], null, null),
            self::event(2, 'ranking', ['ranking' => ['players' => []]]),
            self::hit(3, 4),
        ]);

        self::assertSame(['LMXCONSOLE', 'LMXSCORES'], $this->store->system(self::SYSTEM)?->peers);
        $kept = $this->store->rings[self::SYSTEM . '/' . self::RUN . '/1'];
        self::assertSame(['hit'], array_map(static fn (LiveEvent $e): string => $e->event, $kept));
        self::assertSame([null, 1, 1], array_map(static fn (LiveUpdate $u): ?int => $u->gameSeq, $this->published), 'peers are published too, without a game');
    }

    #[Test]
    public function an_update_carries_the_system_topic_and_the_event(): void {
        $this->intake->accept(self::SYSTEM, self::RUN, [self::hit(1, 7)]);

        self::assertSame('lac/live/3', $this->published[0]->topic());
        self::assertSame(
            ['type' => 'live', 'system' => 3, 'run' => self::RUN, 'gameSeq' => 1, 'replayed' => true, 'event' => self::hit(1, 7)->toArray()],
            $this->published[0]->envelope(),
        );
    }

    #[Test]
    public function an_event_the_agent_held_back_is_flagged_as_a_replay(): void {
        $observed = static fn (string $at, int $seq): LiveEvent => new LiveEvent($seq, 'hit', ['t' => $seq], $at, 1, '0259.game');

        $this->intake->accept(self::SYSTEM, self::RUN, [
            $observed('2026-12-22T17:57:00.000Z', 1), // observed three minutes ago, sent after an outage
            $observed('2026-12-22T17:59:55.000Z', 2), // five seconds ago: live
        ]);

        self::assertSame([true, false], array_map(static fn (LiveUpdate $u): bool => $u->replayed, $this->published));
    }

    #[Test]
    public function the_totals_of_dropped_and_merged_events_are_kept_as_the_agent_reports_them(): void {
        $event = static fn (int $seq, ?int $dropped, ?int $merged): LiveEvent => new LiveEvent($seq, 'hit', ['t' => $seq], null, 1, null, null, false, $dropped, $merged);

        $this->intake->accept(self::SYSTEM, self::RUN, [$event(1, null, null), $event(3, 1, 1)]);
        $this->intake->accept(self::SYSTEM, self::RUN, [$event(4, 1, 2)]);

        $system = $this->store->system(self::SYSTEM);
        self::assertSame(1, $system?->dropped);
        self::assertSame(2, $system?->merged);
        self::assertSame(1, $system?->lostEvents, 'the gap of one event; the totals say why');
    }

    #[Test]
    public function the_game_remembers_its_start_and_that_the_feed_joined_late(): void {
        $this->intake->accept(self::SYSTEM, self::RUN, [
            new LiveEvent(1, 'phase', ['phase' => 'playing'], null, 1, null, '2026-12-21T19:30:00', true),
            self::hit(2, 3),
        ]);

        $game = $this->store->game(self::SYSTEM, self::RUN, 1);
        self::assertSame('2026-12-21T19:30:00', $game?->gameStart);
        self::assertTrue($game?->partial);
        self::assertSame('0259.game', $game?->game);
    }

    #[Test]
    public function a_result_file_written_after_the_start_is_read_with_the_next_state_of_the_agent(): void {
        $rules = new FixedLiveRules(null);
        $intake = new LiveEventIntake(
            $this->store,
            $this->publisher,
            new MockClock('2026-12-22 18:00:00'),
            new LockFactory(new InMemoryStore()),
            rules: $rules,
        );
        $intake->accept(self::SYSTEM, self::RUN, [self::event(1, 'phase', ['phase' => 'playing'])]);
        self::assertNull($this->store->game(self::SYSTEM, self::RUN, 1)?->rules);

        // Without a start nothing tells the file from one of an older game with the same number.
        $rules->rules = FixedLiveRules::teams();
        $intake->refreshRules(self::SYSTEM, self::RUN, '0259.game');
        self::assertNull($this->store->game(self::SYSTEM, self::RUN, 1)?->rules);

        $start = '2026-12-22T18:00:00';
        $intake->accept(self::SYSTEM, self::RUN, [self::event(2, 'phase', ['phase' => 'playing', 'start' => $start], game: null)]);
        $intake->refreshRules(self::SYSTEM, self::RUN, '0259.game');

        self::assertNotNull($this->store->game(self::SYSTEM, self::RUN, 1)?->rules);
        self::assertSame($start, $rules->gameTime);
    }

    #[Test]
    public function the_stored_times_are_utc_whatever_the_zone_of_the_clock(): void {
        $intake = new LiveEventIntake(
            $this->store,
            $this->publisher,
            new MockClock('2026-12-22 18:00:00', 'Europe/Prague'),
            new LockFactory(new InMemoryStore()),
        );

        $intake->accept(self::SYSTEM, self::RUN, [self::hit(1, 1)]);

        self::assertSame('2026-12-22T17:00:00.000Z', $this->store->system(self::SYSTEM)?->updatedAt);
        self::assertSame('2026-12-22T17:00:00.000Z', $this->store->game(self::SYSTEM, self::RUN, 1)?->updatedAt);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function notAPhase(): iterable {
        yield 'no phase' => [['reason' => 'superseded']];
        yield 'a number' => [['phase' => 7]];
        yield 'an unknown name' => [['phase' => 'bogus']];
        yield 'another case' => [['phase' => 'SETUP']];
        yield 'empty' => [['phase' => '']];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[Test]
    #[DataProvider('notAPhase')]
    public function something_that_is_not_a_phase_does_not_reopen_an_ended_game(array $data): void {
        $this->intake->accept(self::SYSTEM, self::RUN, [
            self::event(1, 'phase', ['phase' => 'results', 'start' => '2026-12-22T19:00:00']),
            self::event(2, 'phase', $data + ['start' => '2026-12-22T20:00:00']),
        ]);

        $game = $this->store->game(self::SYSTEM, self::RUN, 1);
        self::assertTrue($game?->ended);
        self::assertSame('results', $game?->phase);
        self::assertSame('2026-12-22T19:00:00', $game?->start, 'the whole event is ignored');
    }

    #[Test]
    public function a_game_that_never_had_a_valid_phase_has_none(): void {
        $this->intake->accept(self::SYSTEM, self::RUN, [self::event(1, 'phase', ['phase' => 'bogus'])]);

        self::assertNull($this->store->game(self::SYSTEM, self::RUN, 1)?->phase);
        self::assertFalse($this->store->game(self::SYSTEM, self::RUN, 1)?->ended);
    }

    #[Test]
    public function a_valid_setup_of_a_new_game_starts_it_open_after_an_ended_one(): void {
        $this->intake->accept(self::SYSTEM, self::RUN, [
            self::event(1, 'phase', ['phase' => 'results']),
            self::event(2, 'phase', ['phase' => 'setup'], 2, '0260.game'),
            self::event(3, 'phase', ['phase' => 'bogus'], 2, '0260.game'),
        ]);

        self::assertTrue($this->store->game(self::SYSTEM, self::RUN, 1)?->ended);
        $second = $this->store->game(self::SYSTEM, self::RUN, 2);
        self::assertFalse($second?->ended);
        self::assertSame('setup', $second?->phase);
        self::assertSame(2, $this->store->system(self::SYSTEM)?->currentGameSeq);
    }

    #[Test]
    public function a_batch_is_written_in_one_commit_and_a_repeat_writes_nothing(): void {
        $batch = [self::hit(1, 1), self::event(2, 'phase', ['phase' => 'setup'], 2), self::hit(3, 3, 2)];

        $this->intake->accept(self::SYSTEM, self::RUN, $batch);
        self::assertSame(1, $this->store->commits);

        $this->intake->accept(self::SYSTEM, self::RUN, $batch);
        self::assertSame(1, $this->store->commits);
    }

    #[Test]
    public function a_failing_publisher_does_not_lose_the_state(): void {
        $intake = new LiveEventIntake(
            $this->store,
            new class implements LiveEventPublisher {
                public function publish(LiveUpdate $update): void {
                    throw new RuntimeException('the hub is down');
                }
            },
            new MockClock('2026-12-22 18:00:00'),
            new LockFactory(new InMemoryStore()),
        );

        $intake->accept(self::SYSTEM, self::RUN, [self::hit(1, 1)]);

        self::assertSame(1, $this->store->game(self::SYSTEM, self::RUN, 1)?->hits);
    }

    /**
     * @return array<string, mixed>
     */
    public static function nested(int $depth): array {
        $value = ['leaf' => true];
        for ($i = 1; $i < $depth; $i++) {
            $value = ['n' => $value];
        }
        return $value;
    }

    /**
     * @return iterable<string, array<string, mixed>>
     */
    public static function invalidMessages(): iterable {
        yield 'no seq' => [['event' => 'hit', 'data' => ['t' => 1]]];
        yield 'seq 0' => [['seq' => 0, 'event' => 'hit', 'data' => ['t' => 1]]];
        yield 'seq as text' => [['seq' => '4', 'event' => 'hit', 'data' => ['t' => 1]]];
        yield 'unknown event' => [['seq' => 1, 'event' => 'explosion', 'data' => []]];
        yield 'no data' => [['seq' => 1, 'event' => 'hit']];
        yield 'data as a list' => [['seq' => 1, 'event' => 'hit', 'data' => [1, 2]]];
        yield 'data nested too deep' => [['seq' => 1, 'event' => 'hit', 'data' => ['a' => self::nested(LiveEvent::MAX_DATA_DEPTH + 1)]]];
        yield 'data too large' => [['seq' => 1, 'event' => 'ranking', 'data' => ['x' => str_repeat('a', LiveEvent::MAX_DATA_BYTES)]]];
    }

    /**
     * @param array<string, mixed> $message
     */
    #[Test]
    #[DataProvider('invalidMessages')]
    public function a_message_that_is_not_a_live_event_is_ignored(array $message): void {
        $message['type'] = 'liveEvent';

        self::assertFalse($this->intake->acceptMessage(self::SYSTEM, self::RUN, $message));
        self::assertNull($this->store->system(self::SYSTEM));
    }

    #[Test]
    public function a_valid_message_is_accepted_with_its_game_fields(): void {
        $message = ['type' => 'liveEvent', 'seq' => 12, 'at' => '2026-12-21T18:31:05.123Z', 'gameSeq' => 3, 'game' => '0259.game', 'gameStart' => '2026-12-21T19:30:00', 'dropped' => 2, 'event' => 'hit', 'data' => ['t' => 61, 'shooter' => 3, 'target' => 5]];

        self::assertTrue($this->intake->acceptMessage(self::SYSTEM, self::RUN, $message));

        $game = $this->store->game(self::SYSTEM, self::RUN, 3);
        self::assertSame('0259.game', $game?->game);
        self::assertSame(61, $game?->lastHitT);
        self::assertSame('2026-12-21T19:30:00', $game?->gameStart);
        self::assertSame(2, $this->store->system(self::SYSTEM)?->dropped);
    }
}
