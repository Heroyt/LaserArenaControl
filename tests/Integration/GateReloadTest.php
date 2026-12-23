<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Info;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\InProcessClient;
use Tests\Support\Pages\GateTypes;
use Tests\Support\Pages\PageWorld;
use Tests\Support\Pages\UsesPageWorld;

/**
 * A gate that is shown again and again: each time it shows the game asked for now, for the time that is left of it.
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:integration`.
 */
final class GateReloadTest extends TestCase
{
    use UsesPageWorld {
        tearDownAfterClass as destroyWorld;
    }

    private static ?GateTypes $gates = null;

    private static function games(): array {
        return [
            'tma'  => 'evo5-0504013-0953_archive-3-team-tma',
            'csgo' => 'evo5-0504011-0026_archive-3-team-csgo',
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
        self::$gates ??= GateTypes::create(['results', 'results.lasermaxx.rankable']);
        PageWorld::idleArena();
    }

    protected function tearDown(): void {
        PageWorld::idleArena();
        parent::tearDown();
    }

    #[Test]
    public function the_reload_time_is_counted_from_the_results_shown_now(): void {
        $this->showManually('tma', time() - 100);
        $first = $this->reloadTime($this->gate('results.lasermaxx.rankable'));

        $this->showManually('tma', time());
        $second = $this->reloadTime($this->gate('results.lasermaxx.rankable'));

        // The results asked for 100 seconds later stay 100 seconds longer (a second of the clock may pass).
        self::assertEqualsWithDelta($first + 100, $second, 2);
    }

    #[Test]
    public function the_results_screen_follows_the_game_shown_now(): void {
        $this->showManually('tma', time());
        $this->gate('results');

        $this->showManually('csgo', time());
        $response = $this->gate('results');

        self::assertStringStartsWith('gate.screens.results.lasermaxx.csgo - ', $response->getHeaderLine('X-Screen'));
    }

    private function showManually(string $name, int $since): void {
        Info::set('gate-game', $this->world()->game($name));
        Info::set('gate-time', $since);
    }

    private function gate(string $screen): ResponseInterface {
        $response = InProcessClient::send('GET', '/gate/' . GateTypes::slug($screen));
        self::assertSame(200, $response->getStatusCode(), substr((string) $response->getBody(), 0, 2000));
        return $response;
    }

    private function reloadTime(ResponseInterface $response): int {
        self::assertTrue($response->hasHeader('X-Reload-Time'));
        return (int) $response->getHeaderLine('X-Reload-Time');
    }
}
