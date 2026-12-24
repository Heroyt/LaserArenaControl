<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveEventIntake;
use App\Agent\Live\LiveGames;
use App\Agent\Live\LiveGameState;
use App\Agent\Live\LiveGameView;
use App\Agent\Live\LiveRules;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Tests\Support\Agent\FixedLiveRules;
use Tests\Support\Agent\FixedLiveSystemDirectory;
use Tests\Support\Agent\InMemoryLiveStateStore;
use Tests\Support\InProcessLiveEventPublisher;

/**
 * Hits, deaths and scores of a live game, and when they must not be taken as complete or current.
 */
final class LiveScoreStateTest extends TestCase
{
    private InMemoryLiveStateStore $store;
    private MockClock $clock;
    private FixedLiveRules $rules;
    private LiveEventIntake $intake;

    protected function setUp(): void {
        $this->store = new InMemoryLiveStateStore();
        $this->clock = new MockClock('2026-12-23 19:00:00', 'Europe/Prague');
        $this->rules = new FixedLiveRules(FixedLiveRules::teams());
        $this->intake = new LiveEventIntake(
            $this->store,
            new InProcessLiveEventPublisher(),
            $this->clock,
            new LockFactory(new InMemoryStore()),
            $this->rules,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function feed(int $seq, string $event, array $data, ?int $merged = null, bool $partial = false): void {
        $data += ['at' => '2026-12-23T19:0' . min(9, $seq) . ':00'];
        $this->intake->accept(1, 'run', [
            new LiveEvent($seq, $event, $data, '2026-12-23T18:00:00.000Z', 1, '0007.game', merged: $merged, partial: $partial),
        ]);
    }

    private function hit(int $seq, int $shooter, int $target, int $t = 10, ?int $merged = null): void {
        $this->feed($seq, 'hit', ['shooter' => $shooter, 'target' => $target, 't' => $t], $merged);
    }

    private function view(): LiveGameView {
        $view = new LiveGames($this->store, new FixedLiveSystemDirectory([1 => 'evo6']), $this->clock)->forSystem(1, 'evo6');
        self::assertNotNull($view);
        return $view;
    }

    /**
     * @return array<int, array{int, int, int, int|null}> Vest => hits, deaths, position, score in the order shown
     */
    private static function table(LiveGameView $view): array {
        $table = [];
        foreach ($view->players as $player) {
            $table[$player['vest']] = [$player['hits'], $player['deaths'], (int) $player['position'], $player['score']];
        }
        return $table;
    }

    #[Test]
    public function the_players_stand_by_the_score_and_the_teams_have_their_sum(): void {
        $this->feed(1, 'phase', ['phase' => 'playing']);
        $this->feed(2, 'ranking', ['ranking' => ['players' => [
            ['vest' => 1, 'name' => 'Alfa', 'team' => 0, 'position' => 1],
            ['vest' => 3, 'name' => 'Charlie', 'team' => 1, 'position' => 2],
        ]]]);
        $this->hit(3, 3, 1);
        $this->hit(4, 3, 1);
        $this->hit(5, 1, 3);
        $this->hit(6, 4, 2, -5); // before the start

        $view = $this->view();

        // Equal scores share a place; among them more hits go first.
        self::assertSame([3 => [2, 1, 1, 150], 1 => [1, 2, 2, 0], 2 => [0, 0, 2, 0], 4 => [0, 0, 2, 0]], self::table($view));
        self::assertNull($view->unscored);
        self::assertNull($view->incompleteSince);
        self::assertSame([[1, 150], [0, 0]], array_map(static fn (array $team): array => [$team['team'], $team['score']], $view->teams));
    }

    #[Test]
    public function a_streak_counts_hits_on_opponents_until_the_player_is_hit(): void {
        $this->feed(1, 'phase', ['phase' => 'playing']);
        $this->hit(2, 1, 3);
        $this->hit(3, 1, 4);
        $this->hit(5, 1, 3);
        $players = array_column($this->view()->players, null, 'vest');
        self::assertSame([3, 3], [$players[1]['streak'], $players[1]['bestStreak']]);

        $this->hit(6, 2, 1); // being hit, even by a teammate, ends it
        $this->hit(7, 1, 3);
        $players = array_column($this->view()->players, null, 'vest');
        self::assertSame([1, 3], [$players[1]['streak'], $players[1]['bestStreak']]);
    }

    #[Test]
    public function a_hit_on_a_teammate_ends_the_streak(): void {
        $this->feed(1, 'phase', ['phase' => 'playing']);
        $this->hit(2, 1, 3);
        $this->hit(3, 1, 4);
        $this->hit(4, 1, 2);
        self::assertSame(0, array_column($this->view()->players, null, 'vest')[1]['streak']);
    }

    #[Test]
    public function the_next_hit_after_a_teammate_starts_a_new_streak(): void {
        $this->feed(1, 'phase', ['phase' => 'playing']);
        $this->hit(2, 1, 3);
        $this->hit(3, 1, 4);
        $this->hit(4, 1, 2);
        $this->hit(5, 1, 3);
        self::assertSame(1, array_column($this->view()->players, null, 'vest')[1]['streak']);
    }

    #[Test]
    public function a_streak_ended_by_a_hit_on_a_teammate_stays_the_best(): void {
        $this->feed(1, 'phase', ['phase' => 'playing']);
        $this->hit(2, 1, 3);
        $this->hit(3, 1, 4);
        $this->hit(4, 1, 2);
        $this->hit(5, 1, 3);
        self::assertSame(2, array_column($this->view()->players, null, 'vest')[1]['bestStreak']);
    }

    #[Test]
    public function a_hit_on_a_mine_is_no_hit_on_a_player(): void {
        $this->feed(1, 'phase', ['phase' => 'playing']);
        $this->hit(2, 1, 3);
        $this->hit(3, 1, 60);
        $view = $this->view();
        $players = array_column($view->players, null, 'vest');

        self::assertArrayNotHasKey(60, $players);
        self::assertNull($view->unscored);
        self::assertNotNull($players[1]['score']);
        self::assertSame([1, 1, 1], [$view->hits, $players[1]['hits'], $players[1]['streak']]);
    }

    #[Test]
    public function a_mine_that_hits_a_player_ends_the_streak_and_counts_as_a_death(): void {
        $this->feed(1, 'phase', ['phase' => 'playing']);
        $this->hit(2, 1, 3);
        $this->hit(3, 1, 4);
        $this->hit(4, 59, 1);
        $view = $this->view();
        $players = array_column($view->players, null, 'vest');

        self::assertArrayNotHasKey(59, $players);
        self::assertSame([0, 2, 1, 2], [$players[1]['streak'], $players[1]['bestStreak'], $players[1]['deaths'], $view->hits]);
        // Two hits on opponents and one death by a mine.
        self::assertSame(2 * 100 - 50, $players[1]['score']);
    }

    #[Test]
    public function without_the_rules_there_are_hits_but_no_score_and_the_console_orders(): void {
        $this->rules->rules = null;
        $this->feed(1, 'phase', ['phase' => 'playing']);
        $this->feed(2, 'ranking', ['ranking' => ['players' => [
            ['vest' => 1, 'name' => 'Alfa', 'team' => 0, 'position' => 1],
            ['vest' => 3, 'name' => 'Charlie', 'team' => 1, 'position' => 2],
        ]]]);
        $this->hit(3, 3, 1);

        $view = $this->view();

        self::assertSame([1 => [0, 1, 1, null], 3 => [1, 0, 2, null]], self::table($view));
        self::assertSame('rules', $view->unscored);
    }

    #[Test]
    public function rules_that_disagree_with_the_console_about_a_team_are_not_used(): void {
        $this->feed(1, 'phase', ['phase' => 'playing']);
        $this->feed(2, 'ranking', ['ranking' => ['players' => [['vest' => 1, 'name' => 'Alfa', 'team' => 1, 'position' => 1]]]]);

        self::assertSame('rules', $this->view()->unscored);
    }

    #[Test]
    public function an_unsupported_game_says_why(): void {
        $this->rules->rules = FixedLiveRules::teams(unsupported: LiveRules::UNSUPPORTED_ACCURACY);
        $this->feed(1, 'phase', ['phase' => 'playing']);

        self::assertSame(LiveRules::UNSUPPORTED_ACCURACY, $this->view()->unscored);
    }

    #[Test]
    public function a_file_read_once_is_not_read_again_and_a_failed_read_keeps_the_rules(): void {
        $this->feed(1, 'phase', ['phase' => 'playing']);
        $this->hit(2, 1, 3);
        $this->feed(3, 'phase', ['phase' => 'over']);
        self::assertSame(1, $this->rules->reads);

        $this->rules->version = '2';
        $this->rules->rules = null;
        $this->hit(4, 1, 3);
        $this->hit(5, 1, 3);
        // The failed read is tried again with the next batch.
        self::assertSame(3, $this->rules->reads);
        self::assertNull($this->view()->unscored);
    }

    #[Test]
    public function a_failed_read_of_the_rules_is_tried_again_but_not_for_ever(): void {
        $rules = $this->rules->rules;
        $this->rules->rules = null;
        $this->feed(1, 'phase', ['phase' => 'playing']);
        $this->rules->rules = $rules;
        $this->hit(2, 1, 3);
        self::assertNull($this->view()->unscored);

        $this->rules->version = '2';
        $this->rules->rules = null;
        $reads = $this->rules->reads;
        for ($seq = 3; $seq < 20; $seq++) {
            $this->hit($seq, 1, 3);
        }
        self::assertSame($reads + LiveEventIntake::MAX_FAILED_READS, $this->rules->reads);
    }

    #[Test]
    public function a_later_file_with_fewer_players_does_not_take_the_roster_away(): void {
        $this->feed(1, 'phase', ['phase' => 'playing']);
        $this->hit(2, 1, 4);

        // The final download missed a pack.
        $rules = $this->rules->rules;
        self::assertNotNull($rules);
        $data = $rules->toArray();
        unset($data['players'][4]);
        $this->rules->rules = LiveRules::fromArray($data);
        $this->rules->version = '2';
        $this->feed(3, 'phase', ['phase' => 'over']);

        $view = $this->view();
        self::assertNull($view->unscored);
        self::assertSame(100, array_column($view->players, 'score', 'vest')[1]);
    }

    #[Test]
    public function hits_lost_before_a_repeated_playing_are_said(): void {
        $this->feed(1, 'phase', ['phase' => 'playing']);
        $this->feed(4, 'phase', ['phase' => 'playing', 'plannedEnd' => '2026-12-23T19:10:00']);

        self::assertNotNull($this->view()->incompleteSince);
    }

    #[Test]
    public function rules_the_screen_rejects_do_not_count_the_streaks_either(): void {
        $this->feed(1, 'phase', ['phase' => 'playing']);
        // The console has vests 1 and 2 in different teams, the rules in one.
        $this->feed(2, 'ranking', ['ranking' => ['players' => [
            ['vest' => 1, 'name' => 'Alfa', 'team' => 0],
            ['vest' => 2, 'name' => 'Bravo', 'team' => 1],
        ]]]);
        $this->hit(3, 1, 2);

        self::assertSame(1, array_column($this->view()->players, null, 'vest')[1]['streak']);
    }

    #[Test]
    public function hits_lost_before_a_peers_event_are_said(): void {
        $this->feed(1, 'phase', ['phase' => 'playing']);
        $this->intake->accept(1, 'run', [new LiveEvent(4, 'peers', ['peers' => []], '2026-12-23T18:00:00.000Z')]);

        self::assertNotNull($this->view()->incompleteSince);
    }

    #[Test]
    public function a_game_stored_before_hits_were_counted_is_incomplete(): void {
        $old = ['systemId' => 1, 'run' => 'run', 'gameSeq' => 1, 'hits' => 12, 'updatedAt' => '2026-12-23T18:00:00.000Z'];

        self::assertNotNull(LiveGameState::fromArray($old)->incompleteSince);
        self::assertNull(LiveGameState::fromArray($old + ['hitMatrix' => []])->incompleteSince);
    }

    #[Test]
    public function hits_before_the_start_and_on_oneself_are_no_part_of_the_total(): void {
        $this->feed(1, 'phase', ['phase' => 'playing']);
        $this->hit(2, 1, 3, -4);
        $this->hit(3, 1, 1);
        $this->hit(4, 1, 3);

        self::assertSame(1, $this->view()->hits);
    }

    #[Test]
    public function a_game_joined_in_the_middle_is_incomplete_from_then(): void {
        $this->feed(1, 'phase', ['phase' => 'playing', 'reason' => 'joined-mid-game'], partial: true);
        $this->hit(2, 1, 3);

        self::assertSame('19:01', $this->view()->incompleteSince);
    }

    #[Test]
    public function a_hit_pack_is_out_for_the_rest_of_its_time_counted_from_the_hit(): void {
        $this->feed(1, 'phase', ['phase' => 'playing', 'start' => '2026-12-23T19:00:00', 'at' => '2026-12-23T19:00:00']);
        // A teammate's hit puts a pack out as any other.
        $this->feed(2, 'hit', ['shooter' => 1, 'target' => 2, 't' => 10, 'at' => '2026-12-23T19:00:10']);
        // A late batch: an older hit must not move the pack's time back.
        $this->feed(3, 'hit', ['shooter' => 3, 'target' => 2, 't' => 2, 'at' => '2026-12-23T19:00:02']);
        $this->clock->modify('+13 seconds');

        $players = array_column($this->view()->players, null, 'vest');

        self::assertSame([2.5, '2026-12-23T19:00:10'], [$players[2]['deadFor'], $players[2]['hitAt']]);
        self::assertNull($players[1]['deadFor']);

        $this->clock->modify('+3 seconds');
        self::assertNull(array_column($this->view()->players, null, 'vest')[2]['deadFor']);
    }

    #[Test]
    public function a_late_hit_made_before_the_shooter_was_hit_does_not_revive_the_ended_streak(): void {
        $this->feed(1, 'phase', ['phase' => 'playing', 'start' => '2026-12-23T19:00:00', 'at' => '2026-12-23T19:00:00']);
        $this->feed(2, 'hit', ['shooter' => 1, 'target' => 3, 't' => 5, 'at' => '2026-12-23T19:00:05']);
        $this->feed(3, 'hit', ['shooter' => 2, 'target' => 1, 't' => 20, 'at' => '2026-12-23T19:00:20']);
        $this->feed(4, 'hit', ['shooter' => 1, 'target' => 4, 't' => 9, 'at' => '2026-12-23T19:00:09']);

        $players = array_column($this->view()->players, null, 'vest');

        self::assertSame([0, 1], [$players[1]['streak'], $players[1]['bestStreak']]);
    }

    #[Test]
    public function nobody_is_out_without_rules_that_say_for_how_long_or_once_the_game_is_over(): void {
        $this->rules->rules = null;
        $this->feed(1, 'phase', ['phase' => 'playing', 'start' => '2026-12-23T19:00:00', 'at' => '2026-12-23T19:00:00']);
        $this->feed(2, 'ranking', ['ranking' => ['players' => [['vest' => 1, 'team' => 0], ['vest' => 2, 'team' => 0]]]]);
        $this->feed(3, 'hit', ['shooter' => 1, 'target' => 2, 't' => 10, 'at' => '2026-12-23T19:00:10']);
        $this->clock->modify('+11 seconds');

        self::assertNull(array_column($this->view()->players, null, 'vest')[2]['deadFor']);

        $this->rules->rules = FixedLiveRules::teams();
        $this->rules->version = '2';
        $this->feed(4, 'hit', ['shooter' => 1, 'target' => 2, 't' => 11, 'at' => '2026-12-23T19:00:11']);
        self::assertSame(5.5, array_column($this->view()->players, null, 'vest')[2]['deadFor']);

        $this->feed(5, 'phase', ['phase' => 'over', 'at' => '2026-12-23T19:00:11']);
        self::assertNull(array_column($this->view()->players, null, 'vest')[2]['deadFor']);
    }

    #[Test]
    public function a_feed_that_starts_with_a_hit_is_incomplete(): void {
        // LAC lost its state (a restart of its store) while the game went on.
        $this->hit(5, 1, 3);

        self::assertSame('19:05', $this->view()->incompleteSince);
    }

    #[Test]
    public function lost_events_make_the_counts_incomplete_from_the_last_one_seen(): void {
        $this->feed(1, 'phase', ['phase' => 'playing']);
        $this->hit(2, 1, 3);
        $this->hit(5, 1, 3);
        $this->hit(6, 1, 3);

        self::assertSame('19:02', $this->view()->incompleteSince);
    }

    #[Test]
    public function replaced_snapshots_lose_no_hit(): void {
        $this->feed(1, 'phase', ['phase' => 'playing']);
        $this->hit(3, 1, 3, merged: 1);

        self::assertNull($this->view()->incompleteSince);
    }

    #[Test]
    public function a_late_hit_on_a_player_does_not_end_a_streak_begun_after_it(): void {
        $this->feed(1, 'phase', ['phase' => 'playing']);
        $this->feed(2, 'hit', ['shooter' => 3, 'target' => 1, 't' => 60, 'at' => '2026-12-22T19:01:00']);
        foreach ([3, 4, 5] as $seq) {
            $this->feed($seq, 'hit', ['shooter' => 1, 'target' => 3, 't' => 60 + $seq, 'at' => '2026-12-22T19:01:0' . $seq]);
        }
        // A pack uploads late a hit it took before the last one.
        $this->feed(6, 'hit', ['shooter' => 4, 'target' => 1, 't' => 30, 'at' => '2026-12-22T19:00:30']);

        self::assertSame(3, array_column($this->view()->players, null, 'vest')[1]['streak']);
    }

    #[Test]
    public function a_silent_agent_interrupts_the_screen_after_a_few_seconds(): void {
        $this->feed(1, 'phase', ['phase' => 'playing']);
        $this->clock->modify('+' . LiveGameView::INTERRUPTED_AFTER_SECONDS . ' seconds');
        self::assertFalse($this->view()->interrupted);

        $this->clock->modify('+1 second');
        self::assertTrue($this->view()->interrupted);
    }
}
