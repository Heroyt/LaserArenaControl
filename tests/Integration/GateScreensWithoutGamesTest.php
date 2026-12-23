<?php

declare(strict_types=1);

namespace Tests\Integration;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\DisposableDatabase;
use Tests\Support\Pages\GateTypes;
use Tests\Support\Pages\PageGolden;
use Tests\Support\Pages\PageProbe;
use Tests\Support\Pages\PageText;
use Tests\Support\Pages\PageWorld;

/**
 * Characterisation of every gate screen of an arena that never played a game (LAC-32): what each shows, and which of
 * them can only answer with an error. Each screen is the only one of a gate of its own.
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:integration`.
 */
final class GateScreensWithoutGamesTest extends TestCase
{
    use DisposableDatabase;

    private static ?GateTypes $gates = null;

    public static function tearDownAfterClass(): void {
        self::$gates?->destroy();
        self::$gates = null;
        parent::tearDownAfterClass();
    }

    protected function setUp(): void {
        parent::setUp();
        $this->requireDisposableDatabase();
        if (PageWorld::hasGames()) {
            self::markTestSkipped('The page tests need a database without games.');
        }
        PageWorld::idleArena();
        self::$gates ??= GateTypes::create();
    }

    public static function screens(): Generator {
        // Screen => status and queries today. `results*` and `live_game` as the only screen of a gate, and `rtsp`
        // without cameras, answer with an error; `vests` needs a game.
        $expected = [
            'vests'                        => [412, 10],
            'timer'                        => [200, 17],
            'image'                        => [200, 14],
            'youtube'                      => [200, 14],
            'music'                        => [200, 15],
            'rtsp'                         => [500, 10],
            'vest_gun_after_game'          => [200, 14],
            'game_status'                  => [200, 14],
            'live_game'                    => [500, 11],
            'idle.stats'                   => [200, 17],
            'idle.stats_cameras'           => [200, 17],
            'idle.highlights'              => [200, 21],
            'idle.highlights_cameras'      => [200, 21],
            'idle.month.stats'             => [200, 16],
            'idle.month.top_players'       => [200, 15],
            'results'                      => [500, 10],
            'results.hidden'               => [500, 10],
            'results.lasermaxx.rankable'   => [500, 10],
            'results.lasermaxx.csgo'       => [500, 10],
            'results.lasermaxx.zakladny'   => [500, 10],
            'results.lasermaxx.100naboju'  => [500, 10],
            'results.lasermaxx.survival'   => [500, 10],
        ];
        foreach (GateTypes::SCREENS as $screen) {
            yield $screen => [$screen, ...$expected[$screen]];
        }
    }

    #[Test]
    #[DataProvider('screens')]
    public function a_screen_of_an_arena_without_games_shows_what_it_showed(string $screen, int $status, int $queries): void {
        $page = $this->screen($screen);

        self::assertSame($status, $page->status, $page->body);
        if ($status === 200) {
            self::assertSame('gate.screens.' . $screen, $page->headers['X-Screen']);
            // The month of the statistics is the current one.
            PageGolden::assert(
                'gate/empty-' . $screen,
                preg_replace('/(měsíce?) \p{Lu}\p{Ll}+ \d{4}/u', '$1 <month>', PageText::lines($page->document->body)),
            );
            return;
        }
        /** @var array{title: string, exception?: array{message: string}} $error */
        $error = json_decode($page->body, true, flags: JSON_THROW_ON_ERROR);
        PageGolden::assert('gate/empty-' . $screen, ['title' => $error['title'], 'message' => $error['exception']['message'] ?? null]);
    }

    #[Test]
    #[DataProvider('screens')]
    public function a_screen_of_an_arena_without_games_runs_no_more_queries_than_today(
        string $screen,
        int    $status,
        int    $queries,
    ): void {
        $page = $this->screen($screen);

        self::assertCount($queries, $page->queries, implode("\n", $page->queries));
    }

    #[Test]
    public function the_default_gate_of_an_installation_rotates_its_idle_screens_and_an_unknown_gate_is_not_found(): void {
        $page = PageProbe::get('/gate', ajax: true);

        self::assertSame(200, $page->status, $page->body);
        self::assertSame('gate.screens.timer', $page->headers['X-Screen']);
        self::assertSame(404, PageProbe::get('/gate/page-test-nothing', ajax: true)->status);
    }

    private function screen(string $screen): PageProbe {
        return PageProbe::get('/gate/' . GateTypes::slug($screen), ajax: true);
    }
}
