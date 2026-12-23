<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveEventIntake;
use App\Core\App;
use App\Core\Info;
use DateTime;
use DateTimeImmutable;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Redis;
use Tests\Support\Pages\GateTypes;
use Tests\Support\Pages\PageProbe;
use Tests\Support\Pages\PageWorld;
use Tests\Support\Pages\UsesPageWorld;

/**
 * The default gate of an installation with the live feed: which of the live screen and the results of the last game it
 * shows as the next game is loaded, armed, played and imported.
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:integration`.
 */
final class GateLiveTest extends TestCase
{
    use UsesPageWorld {
        tearDownAfterClass as destroyWorld;
    }

    /** The evo5 system of an installation */
    private const int SYSTEM = 1;

    private static ?GateTypes $gates = null;

    private int $seq = 0;
    private string $run = '';

    private static function games(): array {
        return [
            'last' => 'evo5-0504013-0953_archive-3-team-tma',
            'next' => 'evo5-0504011-0026_archive-3-team-csgo',
        ];
    }

    public static function tearDownAfterClass(): void {
        self::$gates?->destroy();
        self::$gates = null;
        self::destroyWorld();
    }

    protected function setUp(): void {
        parent::setUp();
        $this->world();
        self::$gates ??= GateTypes::create(['results']);
        PageWorld::idleArena();
        $this->clearLive();
        $this->run = 'gate-' . bin2hex(random_bytes(4));
        $this->seq = 0;
        // The next game is not imported yet; the last one ended a minute ago.
        $this->finished('next', 86400);
        $this->finished('last', 60);
    }

    protected function tearDown(): void {
        $this->clearLive();
        PageWorld::idleArena();
        parent::tearDown();
    }

    #[Test]
    public function the_results_stay_until_the_next_game_is_played_and_the_live_screen_until_it_is_imported(): void {
        $this->assertGate('results', 'game_ended');

        $this->loaded();
        $this->phase(1, 'setup');
        $this->assertGate('results', 'game_ended');

        $this->phase(1, 'entry');
        $this->assertGate('results', 'game_ended');

        $this->phase(1, 'playing');
        $this->assertGate('live_game', 'game_playing');

        $this->phase(1, 'over');
        $this->assertGate('live_game', 'game_playing');

        $this->phase(1, 'idle');
        $this->assertGate('live_game', 'game_playing');

        // The import: the game is in the database and its end is the newest.
        Info::set('evo5-game-loaded', null);
        $this->finished('next', 2);
        $this->assertGate('vest_gun_after_game', 'game_ended');
        $this->finished('next', 25);
        $this->assertGate('results', 'game_ended');

        // The game after is loaded and armed within half a minute.
        $this->loaded();
        $this->phase(2, 'setup');
        $this->assertGate('results', 'game_ended');
        $this->phase(2, 'entry');
        $this->assertGate('results', 'game_ended');

        $this->phase(2, 'playing');
        $this->assertGate('live_game', 'game_playing');
    }

    #[Test]
    public function results_asked_for_by_the_staff_stay_over_a_game_being_played(): void {
        $this->phase(1, 'playing');
        Info::set('gate-game', $this->world()->game('last'));
        Info::set('gate-time', time());

        $this->assertGate('results', 'results_manual');

        Info::set('gate-time', time() - 121);
        $this->assertGate('live_game', 'game_playing');
    }

    #[Test]
    public function a_gate_without_a_live_screen_keeps_the_results_while_the_next_game_is_played(): void {
        $this->phase(1, 'playing');

        $page = PageProbe::get('/gate/' . GateTypes::slug('results'), ajax: true);

        self::assertStringContainsString('gate.screens.results', $page->headers['X-Screen']);
    }

    private function assertGate(string $screen, string $trigger): void {
        $page = PageProbe::get('/gate', ajax: true);

        self::assertSame(200, $page->status, $page->body);
        self::assertStringContainsString('gate.screens.' . $screen, $page->headers['X-Screen']);
        self::assertStringEndsWith($trigger, $page->headers['X-Trigger']);
    }

    /** The console reports a phase of its game `$game`, whose result file is that of the world's next game at first */
    private function phase(int $game, string $phase): void {
        $intake = App::getService('agent.live.intake');
        assert($intake instanceof LiveEventIntake);
        $file = $game === 1 ? $this->world()->game('next')->resultsFile . '.game' : '9999.game';
        $intake->accept(self::SYSTEM, $this->run, [new LiveEvent(++$this->seq, 'phase', ['phase' => $phase], null, $game, $file)]);
    }

    /** LAC loaded a game into the console just now */
    private function loaded(): void {
        $game = clone $this->world()->game('next');
        $game->fileTime = new DateTime();
        $game->start = null;
        $game->end = null;
        Info::set('evo5-game-loaded', $game);
    }

    private function finished(string $name, int $ago): void {
        DB::update(
            'evo5_games',
            ['end' => new DateTimeImmutable('-' . $ago . ' seconds')],
            ['code = %s', $this->world()->code($name)],
        );
    }

    private function clearLive(): void {
        $redis = App::getService('redis');
        assert($redis instanceof Redis);
        $keys = $redis->keys('lac:live:' . self::SYSTEM . '*');
        if (is_array($keys) && $keys !== []) {
            $redis->del($keys);
        }
    }
}
