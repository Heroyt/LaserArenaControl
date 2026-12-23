<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveEventIntake;
use App\Agent\Live\LiveGames;
use App\Gate\Screens\LiveGameScreen;
use Lsr\Core\Templating\Latte;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Tests\Support\Agent\FixedLiveSystemDirectory;
use Tests\Support\Agent\InMemoryLiveStateStore;
use Tests\Support\InProcessLiveEventPublisher;

/**
 * When the live screen takes the gate: while the console of one of the gate's systems has a game in the arena, and
 * only then, so that the gate falls through to the results screen (and the idle screens) otherwise.
 */
final class LiveGameScreenTest extends TestCase
{
    private MockClock $clock;
    private LiveEventIntake $intake;
    private LiveGames $games;
    private LiveGameScreen $screen;

    protected function setUp(): void {
        $store = new InMemoryLiveStateStore();
        $this->clock = new MockClock('2026-12-22 19:00:00', 'Europe/Prague');
        $this->intake = new LiveEventIntake($store, new InProcessLiveEventPublisher(), $this->clock, new LockFactory(new InMemoryStore()));
        $this->games = new LiveGames($store, new FixedLiveSystemDirectory([1 => 'evo5', 2 => 'evo6']), $this->clock);
        $this->screen = new LiveGameScreen($this->createStub(Latte::class), $this->games);
    }

    private function phase(int $systemId, string $phase, int $seq = 1): void {
        $this->intake->accept($systemId, 'run', [new LiveEvent($seq, 'phase', ['phase' => $phase], null, 1, '0259.game')]);
    }

    #[Test]
    public function it_is_inactive_without_a_live_game(): void {
        self::assertFalse($this->screen->setSystems(['evo5', 'evo6'])->isActive());
    }

    #[Test]
    public function it_is_active_while_a_game_is_played_and_until_its_result_is_imported(): void {
        $this->screen->setSystems(['evo5', 'evo6']);

        $this->phase(1, 'playing');
        self::assertTrue($this->screen->isActive());

        $this->phase(1, 'results', 2);
        self::assertTrue($this->screen->isActive());

        // The console is idle long before the file is imported: the screen keeps the ended game, for the set time.
        $this->phase(1, 'idle', 3);
        $this->clock->sleep(120);
        self::assertTrue($this->screen->isActive());

        $this->clock->sleep(1);
        self::assertFalse($this->screen->isActive());
    }

    #[Test]
    public function a_loading_cancelled_before_the_game_hands_the_gate_over(): void {
        $this->screen->setSystems(['evo5']);

        $this->phase(1, 'entry');
        $this->phase(1, 'idle', 2);

        self::assertFalse($this->screen->isActive());
    }

    #[Test]
    public function a_game_waiting_for_its_results_is_over_and_does_not_miss_the_agent(): void {
        $this->phase(1, 'playing');
        $this->phase(1, 'over', 2);
        $this->phase(1, 'idle', 3);
        $this->clock->sleep(60);

        $view = $this->games->current(['evo5']);

        self::assertNotNull($view);
        self::assertSame('over', $view->phase);
        self::assertTrue($view->awaitingResults);
        self::assertFalse($view->interrupted);

        // After the set time the silence is told again, as before.
        $this->phase(1, 'over', 4);
        $this->clock->sleep(61);
        self::assertTrue($this->games->current(['evo5'])?->interrupted);
    }

    #[Test]
    public function a_game_being_played_goes_before_one_waiting_for_its_results(): void {
        $this->phase(1, 'playing');
        $this->phase(2, 'playing');
        $this->clock->sleep(1);
        $this->phase(1, 'over', 2);

        self::assertSame(2, $this->games->current(['evo5', 'evo6'])?->systemId);
    }

    #[Test]
    public function it_looks_only_at_the_systems_of_its_gate(): void {
        $this->phase(2, 'playing');

        self::assertFalse($this->screen->setSystems(['evo5'])->isActive());
        self::assertTrue($this->screen->setSystems(['evo6'])->isActive());
        self::assertTrue($this->screen->setSystems(['evo5', 'evo6'])->isActive());
    }

    #[Test]
    public function a_feed_that_went_quiet_hands_the_gate_over(): void {
        $this->screen->setSystems(['evo5']);
        $this->phase(1, 'playing');
        self::assertTrue($this->screen->isActive());

        $this->clock->modify('+11 minutes');

        self::assertFalse($this->screen->isActive());
    }
}
