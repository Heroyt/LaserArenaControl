<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveEventIntake;
use App\Agent\Live\LiveGames;
use App\Agent\Live\LiveGameView;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Tests\Support\Agent\FixedLiveSystemDirectory;
use Tests\Support\Agent\InMemoryLiveStateStore;
use Tests\Support\InProcessLiveEventPublisher;

/**
 * What a screen is told of a live game: the clock-dependent parts are worked out from the stored state and the time
 * of the request, in the zone LAC runs in (the console's local time has no zone).
 */
final class LiveGameViewTest extends TestCase
{
    private const string RUN = '6f1c';

    private InMemoryLiveStateStore $store;
    private MockClock $clock;
    private LiveEventIntake $intake;

    protected function setUp(): void {
        $this->store = new InMemoryLiveStateStore();
        $this->clock = new MockClock('2026-12-22 19:00:00', 'Europe/Prague');
        $this->intake = new LiveEventIntake(
            $this->store,
            new InProcessLiveEventPublisher(),
            $this->clock,
            new LockFactory(new InMemoryStore()),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function feed(int $systemId, int $seq, string $event, array $data, int $gameSeq = 1): void {
        $this->intake->accept($systemId, self::RUN, [new LiveEvent($seq, $event, $data, '2026-12-22T18:00:00.000Z', $gameSeq, '0259.game')]);
    }

    private function views(int $systemId = 1, string $type = 'evo6'): ?LiveGameView {
        return new LiveGames($this->store, new FixedLiveSystemDirectory([$systemId => $type]), $this->clock)
            ->forSystem($systemId, $type);
    }

    #[Test]
    public function a_running_game_counts_down_to_its_planned_end(): void {
        $this->feed(1, 1, 'phase', ['phase' => 'playing', 'start' => '2026-12-22T19:00:00', 'plannedEnd' => '2026-12-22T19:15:00']);
        $this->clock->modify('+200 seconds');

        $view = $this->views();

        self::assertNotNull($view);
        self::assertSame(700, $view->remainingSeconds);
        self::assertSame(900, $view->lengthSeconds);
        self::assertNull($view->startsInSeconds);
        self::assertTrue($view->isShown());
    }

    #[Test]
    public function the_remaining_time_never_goes_below_zero(): void {
        $this->feed(1, 1, 'phase', ['phase' => 'playing', 'start' => '2026-12-22T19:00:00', 'plannedEnd' => '2026-12-22T19:15:00']);
        $this->clock->modify('+16 minutes');
        $this->feed(1, 2, 'hit', ['t' => 900, 'shooter' => 1, 'target' => 2]);

        self::assertSame(0, $this->views()?->remainingSeconds);
    }

    #[Test]
    public function without_a_planned_end_the_last_checkpoint_of_the_console_carries_the_count(): void {
        $this->feed(1, 1, 'phase', ['phase' => 'playing']);
        $this->feed(1, 2, 'remaining', ['seconds' => 300, 'at' => '2026-12-22T18:00:00.000Z']);
        $this->clock->modify('+100 seconds');

        self::assertSame(200, $this->views()?->remainingSeconds);
    }

    #[Test]
    public function while_the_players_enter_the_view_counts_to_the_start(): void {
        $this->feed(1, 1, 'phase', ['phase' => 'entry', 'start' => '2026-12-22T19:00:20']);

        $view = $this->views();

        self::assertSame(20, $view?->startsInSeconds);
        self::assertNull($view?->remainingSeconds);
    }

    #[Test]
    public function a_game_that_is_over_has_nothing_left_but_is_still_shown_until_its_result_is_imported(): void {
        $this->feed(1, 1, 'phase', ['phase' => 'over', 'start' => '2026-12-22T18:45:00', 'plannedEnd' => '2026-12-22T19:00:00']);
        self::assertSame(0, $this->views()?->remainingSeconds);
        self::assertTrue($this->views()?->isShown());

        $this->feed(1, 2, 'phase', ['phase' => 'results']);
        self::assertTrue($this->views()?->isShown());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function phases(): iterable {
        yield 'setup is the vests screen' => ['setup', false];
        yield 'idle is nothing' => ['idle', false];
        yield 'entry' => ['entry', true];
        yield 'playing' => ['playing', true];
    }

    #[Test]
    #[DataProvider('phases')]
    public function only_the_phases_of_a_game_in_the_arena_are_shown(string $phase, bool $shown): void {
        $this->feed(1, 1, 'phase', ['phase' => $phase]);

        self::assertSame($shown, $this->views()?->isShown());
    }

    #[Test]
    public function a_feed_that_went_quiet_is_no_longer_live(): void {
        $this->feed(1, 1, 'phase', ['phase' => 'playing', 'start' => '2026-12-22T19:00:00', 'plannedEnd' => '2026-12-22T19:15:00']);

        $this->clock->modify('+' . LiveGameView::STALE_AFTER_SECONDS . ' seconds');
        self::assertTrue($this->views()?->isShown());

        $this->clock->modify('+1 second');
        $view = $this->views();
        self::assertTrue($view?->stale);
        self::assertFalse($view?->isShown());
    }

    #[Test]
    public function the_ranking_is_reduced_to_who_stands_where(): void {
        $this->feed(1, 1, 'phase', ['phase' => 'playing']);
        $this->feed(1, 2, 'ranking', ['ranking' => [
            'mode' => '02-s-dm-BM',
            'players' => [
                ['vest' => 4, 'name' => 'Jana', 'code' => 'ABC-123', 'team' => 2, 'position' => 1],
                ['vest' => 6, 'name' => 'Petr', 'team' => 0],
                ['name' => 'no vest'],
                'not a player',
            ],
            'teams' => [['team' => 2, 'name' => 'Modrý tým', 'players' => 2], ['name' => 'no team']],
        ]]);

        $view = $this->views();

        self::assertSame('02-s-dm-BM', $view?->mode);
        $none = ['code' => null, 'hits' => 0, 'deaths' => 0, 'ownHits' => 0, 'score' => null, 'streak' => 0, 'bestStreak' => 0, 'deadFor' => null, 'hitAt' => null, 'power' => null];
        self::assertSame(
            [
                ['vest' => 4, 'name' => 'Jana', 'team' => 2, 'position' => 1] + $none + ['genitive' => 'Jany', 'gender' => 'f'],
                ['vest' => 6, 'name' => 'Petr', 'team' => 0, 'position' => null] + $none + ['genitive' => 'Petra', 'gender' => 'm'],
            ],
            $view?->players,
        );
        self::assertSame(
            [
                ['team' => 0, 'name' => '', 'players' => 1, 'hits' => 0, 'score' => null],
                ['team' => 2, 'name' => 'Modrý tým', 'players' => 1, 'hits' => 0, 'score' => null],
            ],
            $view?->teams,
        );
        self::assertStringNotContainsString('ABC-123', json_encode($view?->toArray(), JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function the_gate_shows_the_system_that_was_heard_from_last(): void {
        $this->feed(1, 1, 'phase', ['phase' => 'playing']);
        $this->clock->modify('+5 seconds');
        $this->intake->accept(2, 'other-run', [new LiveEvent(1, 'phase', ['phase' => 'playing'], null, 1, '0001.game')]);
        $this->clock->modify('+5 seconds');
        $this->intake->accept(3, 'idle-run', [new LiveEvent(1, 'phase', ['phase' => 'idle'], null, 1, '0002.game')]);
        $this->clock->modify('+5 seconds');
        $this->intake->accept(4, 'laserforce-run', [new LiveEvent(1, 'phase', ['phase' => 'playing'], null, 1, '0003.game')]);

        $games = new LiveGames(
            $this->store,
            new FixedLiveSystemDirectory([1 => 'evo5', 2 => 'evo6', 3 => 'evo6', 4 => 'laserforce']),
            $this->clock,
        );

        self::assertSame(2, $games->current(['evo5', 'evo6'])?->systemId, 'the newest of the shown games of the asked types');
        self::assertSame(1, $games->current(['evo5'])?->systemId);
        self::assertSame(2, $games->current(['evo6'])?->systemId, 'an idle console that spoke later does not take the gate');
        self::assertNull($games->current([]));
    }
}
