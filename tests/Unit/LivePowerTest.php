<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveEventIntake;
use App\Agent\Live\LiveGames;
use App\Agent\Live\LiveGameState;
use App\Agent\Live\LiveGameView;
use PHPUnit\Framework\Attributes\DataProvider;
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
 * The powers of the packs as the console's log reports them: one per pack, the timed ones end by themselves, a shield
 * when it is used up.
 */
final class LivePowerTest extends TestCase
{
    private InMemoryLiveStateStore $store;
    private MockClock $clock;
    private LiveEventIntake $intake;
    private int $seq = 0;

    protected function setUp(): void {
        $this->store = new InMemoryLiveStateStore();
        $this->clock = new MockClock('2026-12-23 19:00:00', 'Europe/Prague');
        $this->intake = new LiveEventIntake(
            $this->store,
            new InProcessLiveEventPublisher(),
            $this->clock,
            new LockFactory(new InMemoryStore()),
            new FixedLiveRules(FixedLiveRules::teams()),
        );
        $this->feed('phase', ['phase' => 'playing', 'start' => '2026-12-23T19:00:00', 'plannedEnd' => '2026-12-23T19:15:00']);
    }

    #[Test]
    public function a_power_shows_on_the_player_and_its_pickup_scores(): void {
        $this->power(1, 'spy', true, '19:00:00');

        $player = $this->player(1);
        self::assertSame(['type' => 'spy', 'since' => '2026-12-23T19:00:00+01:00', 'left' => 31], $player['power']);
        self::assertSame(75, $player['score']);
    }

    #[Test]
    public function a_new_power_replaces_the_old_one_whose_off_ends_nothing(): void {
        $this->power(1, 'spy', true, '19:00:00');
        $this->power(1, 'blast', true, '19:00:05');
        $this->power(1, 'spy', false, '19:00:06');

        $this->clock->sleep(8);
        $player = $this->player(1);
        self::assertSame('blast', $player['power']['type']);
        // Both pickups score.
        self::assertSame(150, $player['score']);
    }

    #[Test]
    public function an_off_of_its_power_ends_it(): void {
        $this->power(1, 'stealth', true, '19:00:00');
        $this->power(1, 'stealth', false, '19:00:09');

        self::assertNull($this->player(1)['power']);
    }

    #[Test]
    public function an_off_for_a_power_the_pack_does_not_have_is_ignored(): void {
        $this->power(2, 'shield', false, '19:00:00');
        $this->power(1, 'spy', true, '19:00:01');
        $this->power(1, 'shield', false, '19:00:02');

        self::assertNull($this->player(2)['power']);
        self::assertSame(0, $this->player(2)['score']);
        self::assertSame('spy', $this->player(1)['power']['type']);
    }

    #[Test]
    #[DataProvider('times')]
    public function a_timed_power_ends_without_an_off_after_its_time(string $type, int $seconds): void {
        $this->power(1, $type, true, '19:00:00');

        $this->clock->sleep($seconds);
        self::assertSame($type, $this->player(1)['power']['type']);
        $this->clock->sleep(2);
        self::assertNull($this->player(1)['power']);
    }

    /** @return iterable<string, array{string, int}> */
    public static function times(): iterable {
        yield 'spy' => ['spy', 30];
        yield 'stealth' => ['stealth', 30];
        yield 'blast' => ['blast', 20];
        yield 'an unknown one' => ['freeze', 30];
        yield 'a pickup the pod told of' => ['unknown', 30];
    }

    #[Test]
    public function a_shield_has_no_time_and_ends_with_the_next_hit_on_its_pack(): void {
        $this->power(1, 'shield', true, '19:00:00');
        $this->clock->sleep(600);
        // Its own hits do not use it up.
        $this->hit(1, 3, '19:10:00');
        self::assertSame(['type' => 'shield', 'since' => '2026-12-23T19:00:00+01:00', 'left' => null], $this->player(1)['power']);

        $this->hit(3, 1, '19:10:01');
        self::assertNull($this->player(1)['power']);
    }

    #[Test]
    public function a_hit_from_before_the_shield_does_not_end_it_even_when_it_arrives_later(): void {
        $this->power(1, 'shield', true, '19:00:05');
        $this->hit(3, 1, '19:00:03');

        self::assertSame('shield', $this->player(1)['power']['type']);
    }

    #[Test]
    public function a_hit_after_the_shield_ends_it_even_when_the_on_arrives_later(): void {
        $this->hit(3, 1, '19:00:07');
        $this->power(1, 'shield', true, '19:00:05');

        self::assertNull($this->player(1)['power']);
    }

    #[Test]
    public function a_death_does_not_end_a_timed_power(): void {
        $this->power(1, 'spy', true, '19:00:00');
        $this->hit(3, 1, '19:00:02');

        self::assertSame('spy', $this->player(1)['power']['type']);
    }

    #[Test]
    public function an_older_on_arriving_late_does_not_replace_the_newer_power(): void {
        $this->power(1, 'blast', true, '19:00:05');
        $this->power(1, 'spy', true, '19:00:01');

        self::assertSame('blast', $this->player(1)['power']['type']);
    }

    #[Test]
    public function powers_end_with_the_game(): void {
        $this->power(1, 'shield', true, '19:00:00');
        $this->feed('phase', ['phase' => 'over']);

        self::assertNull($this->player(1)['power']);
    }

    #[Test]
    public function an_unknown_pickup_ends_by_the_off_of_any_power(): void {
        $this->feed('power', ['vest' => 1, 'power' => 'unknown', 'on' => true, 'at' => '2026-12-23T19:00:00+01:00', 'pod' => 59]);

        self::assertSame(59, $this->view()->pickups[0]['pod']);

        $this->power(1, 'shield', false, '19:00:05');

        self::assertNull($this->player(1)['power']);
    }

    #[Test]
    public function a_power_lasts_as_long_as_its_pod_s_profile_says(): void {
        $this->feed('pods', ['pods' => [
            ['unit' => 59, 'powers' => [['power' => 'spy', 'seconds' => 45]]],
            ['unit' => 60, 'powers' => [['power' => 'blast', 'seconds' => 12], ['power' => 'shield', 'strength' => 25]]],
        ]]);
        $this->feed('power', ['vest' => 1, 'power' => 'spy', 'on' => true, 'at' => '2026-12-23T19:00:00+01:00', 'pod' => 59]);
        // Without its pod named: the profile of any pod of the game that gives the power.
        $this->power(2, 'blast', true, '19:00:00');

        self::assertSame([46, 13], [$this->player(1)['power']['left'], $this->player(2)['power']['left']]);
    }

    #[Test]
    public function the_profile_of_a_stray_pod_does_not_time_its_power(): void {
        $this->feed('pods', ['pods' => [
            ['unit' => 58, 'powers' => [['power' => 'spy', 'seconds' => 45]]],
            ['unit' => 59, 'powers' => [['power' => 'spy', 'seconds' => 45]]],
        ]]);
        $this->feed('power', ['vest' => 1, 'power' => 'spy', 'on' => true, 'at' => '2026-12-23T19:00:00+01:00', 'pod' => 59, 'stray' => true]);

        self::assertSame(31, $this->player(1)['power']['left']);
    }

    #[Test]
    public function a_base_hit_is_told_once_and_the_pack_s_receipt_is_not(): void {
        $this->feed('lives', ['at' => '2026-12-23T19:01:00+01:00', 'pod' => 59, 'team' => 0, 'taken' => 100]);
        $this->feed('lives', ['at' => '2026-12-23T19:01:01+01:00', 'pod' => 59, 'vest' => 1, 'left' => 897]);

        self::assertSame([['t' => 60, 'seq' => 2, 'team' => 0, 'vest' => null, 'taken' => 100]], $this->view()->lives);
    }

    #[Test]
    public function an_unconfirmed_pickup_counts_and_shows_only_once_the_pack_shows_it_got_it(): void {
        $this->doubted(1, 'shield', '19:00:00');

        self::assertSame([0, null], [$this->player(1)['score'], $this->player(1)['power']]);
        self::assertTrue($this->view()->pickups[0]['unconfirmed']);

        $this->feed('lives', ['at' => '2026-12-23T19:00:05+01:00', 'pod' => 59, 'vest' => 1, 'left' => 897]);
        $this->feed('lives', ['at' => '2026-12-23T19:00:09+01:00', 'pod' => 59, 'vest' => 1, 'left' => 897]);

        self::assertSame([75, 'shield'], [$this->player(1)['score'], $this->player(1)['power']['type'] ?? null]);
    }

    #[Test]
    public function an_off_confirms_an_unconfirmed_pickup_and_ends_it(): void {
        $this->doubted(1, 'unknown', '19:00:00');
        $this->power(1, 'shield', false, '19:00:20');

        self::assertSame([75, null], [$this->player(1)['score'], $this->player(1)['power']]);
    }

    #[Test]
    public function an_unconfirmed_pickup_does_not_take_the_power_the_pack_has(): void {
        $this->power(1, 'shield', true, '19:00:00');
        $this->doubted(1, 'spy', '19:00:10');
        // The "off" of another power says nothing of the spy.
        $this->power(1, 'blast', false, '19:00:15');

        self::assertSame([75, 'shield'], [$this->player(1)['score'], $this->player(1)['power']['type'] ?? null]);
    }

    #[Test]
    public function a_later_pickup_the_pack_got_supersedes_the_doubted_one(): void {
        $this->doubted(1, 'shield', '19:00:00');
        $this->power(1, 'spy', true, '19:00:10');
        $this->power(1, 'spy', false, '19:00:20');

        self::assertSame(75, $this->player(1)['score']);
    }

    /**
     * The pickups of a game where a team's base gave shields six times to four packs (24), as the agent sent them: 12
     * marked unconfirmed. Times shifted.
     */
    #[Test]
    public function the_pickups_of_a_base_count_only_for_the_packs_that_showed_them(): void {
        foreach (file(__DIR__ . '/../Fixtures/Agent/base-pickups.ndjson', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $event = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
            $this->feed($event['event'], $event['data']);
        }
        $state = $this->store->game(1, 'run', 1);
        self::assertNotNull($state);

        $counts = array_map(static fn (array $power): int => $power['count'], $state->powers);
        ksort($counts);
        self::assertSame([1 => 5, 3 => 5, 8 => 3, 12 => 5], $counts);
        self::assertSame(24, count($state->pickups));
    }

    #[Test]
    public function a_state_stored_before_powers_reads_without_them(): void {
        $this->power(1, 'spy', true, '19:00:00');
        $state = $this->store->game(1, 'run', 1);
        self::assertNotNull($state);
        $old = $state->toArray();
        unset($old['powers']);

        self::assertSame([], LiveGameState::fromArray($old)->powers);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function feed(string $event, array $data): void {
        $this->intake->accept(1, 'run', [new LiveEvent(++$this->seq, $event, $data, '2026-12-23T18:00:00.000Z', 1, '0007.game')]);
    }

    private function hit(int $shooter, int $target, string $time): void {
        $this->feed('hit', ['shooter' => $shooter, 'target' => $target, 't' => 10, 'at' => '2026-12-23T' . $time]);
    }

    private function power(int $vest, string $type, bool $on, string $time): void {
        $this->feed('power', ['vest' => $vest, 'power' => $type, 'on' => $on, 'at' => '2026-12-23T' . $time . '+01:00']);
    }

    private function view(): LiveGameView {
        $view = new LiveGames($this->store, new FixedLiveSystemDirectory([1 => 'evo6']), $this->clock)->forSystem(1, 'evo6');
        self::assertInstanceOf(LiveGameView::class, $view);
        return $view;
    }

    /**
     * @return array<string, mixed>
     */
    private function player(int $vest): array {
        return array_column($this->view()->players, null, 'vest')[$vest];
    }

    /** A pickup of a team the agent has no sign the pack got. */
    private function doubted(int $vest, string $type, string $time): void {
        $this->feed('power', [
            'vest' => $vest, 'power' => $type, 'on' => true, 'at' => '2026-12-23T' . $time . '+01:00', 'pod' => 59,
            'unconfirmed' => true,
        ]);
    }
}
