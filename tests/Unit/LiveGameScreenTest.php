<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\Live\InProcessLiveEventPublisher;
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

/**
 * When the live screen takes the gate: while the console of one of the gate's systems has a game in the arena, and
 * only then, so that the gate falls through to the results screen (and the idle screens) otherwise.
 */
final class LiveGameScreenTest extends TestCase
{
    private MockClock $clock;
    private LiveEventIntake $intake;
    private LiveGameScreen $screen;

    protected function setUp(): void {
        $store = new InMemoryLiveStateStore();
        $this->clock = new MockClock('2026-12-22 19:00:00', 'Europe/Prague');
        $this->intake = new LiveEventIntake($store, new InProcessLiveEventPublisher(), $this->clock, new LockFactory(new InMemoryStore()));
        $this->screen = new LiveGameScreen(
            $this->createStub(Latte::class),
            new LiveGames($store, new FixedLiveSystemDirectory([1 => 'evo5', 2 => 'evo6']), $this->clock),
        );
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

        $this->phase(1, 'idle', 3);
        self::assertFalse($this->screen->isActive());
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
