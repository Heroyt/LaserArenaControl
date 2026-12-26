<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Gate\Logic\ScreenTriggerType;
use App\Gate\Models\GateScreenModel;
use App\Gate\Models\GateType;
use App\Gate\Screens\GateScreen;
use App\Gate\Settings\TimerSettings;
use Generator;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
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
        // Screen => status and queries today (`null`: the default gate takes the screen's place, and what its screens
        // run depends on which one the clock picked). `vests` needs a game.
        $expected = [
            'vests'                        => [412, 10],
            'timer'                        => [200, 17],
            'image'                        => [200, 14],
            'youtube'                      => [200, 14],
            'music'                        => [200, 15],
            'rtsp'                         => [200, null],
            'vest_gun_after_game'          => [200, 14],
            'game_status'                  => [200, 14],
            'live_game'                    => [200, null],
            'idle.stats'                   => [200, 17],
            'idle.stats_cameras'           => [200, 17],
            'idle.highlights'              => [200, 21],
            'idle.highlights_cameras'      => [200, 21],
            'idle.month.stats'             => [200, 16],
            'idle.month.top_players'       => [200, 15],
            'results'                      => [200, null],
            'results.hidden'               => [200, null],
            'results.lasermaxx.rankable'   => [200, null],
            'results.lasermaxx.csgo'       => [200, null],
            'results.lasermaxx.zakladny'   => [200, null],
            'results.lasermaxx.100naboju'  => [200, null],
            'results.lasermaxx.survival'   => [200, null],
        ];
        foreach (GateTypes::SCREENS as $screen) {
            yield $screen => [$screen, ...$expected[$screen]];
        }
    }

    #[Group('golden')]
    #[Test]
    #[DataProvider('screens')]
    public function a_screen_of_an_arena_without_games_shows_what_it_showed(string $screen, int $status, ?int $queries): void {
        PageGolden::page('gate/empty-' . $screen, function () use ($screen, $status, $queries): ?array {
            $page = $this->screen($screen);

            self::assertSame($status, $page->status, $page->body);
            if ($queries === null) {
                // The screen cannot be shown: the timer of the default gate is.
                self::assertSame('gate.screens.timer', $page->headers['X-Screen']);
                return null;
            }
            if ($status === 200) {
                self::assertSame('gate.screens.' . $screen, $page->headers['X-Screen']);
                // The month of the statistics is the current one.
                return preg_replace('/(měsíce?) \p{Lu}\p{Ll}+ \d{4}/u', '$1 <month>', PageText::lines($page->document->body));
            }
            /** @var array{title: string, exception?: array{message: string}} $error */
            $error = json_decode($page->body, true, flags: JSON_THROW_ON_ERROR);
            return ['title' => $error['title'], 'message' => $error['exception']['message'] ?? null];
        });
    }

    public static function queryCounts(): Generator {
        foreach (self::screens() as $name => [$screen, $status, $queries]) {
            if ($queries !== null) {
                yield $name => [$screen, $queries];
            }
        }
    }

    #[Test]
    #[DataProvider('queryCounts')]
    public function a_screen_of_an_arena_without_games_runs_no_more_queries_than_today(string $screen, int $queries): void {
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

    #[Test]
    public function a_timer_with_a_camera_screen_without_cameras_shows_it_empty(): void {
        $gate = $this->timerGate('page-test-timer-rtsp', [GateScreenModel::createFromScreen($this->service('rtsp'))]);
        try {
            $page = PageProbe::get('/gate/page-test-timer-rtsp', ajax: true);

            self::assertSame(200, $page->status, $page->body);
            self::assertNotNull($page->document->querySelector('.streams'));
            self::assertNull($page->document->querySelector('.streams video'));
        } finally {
            $this->deleteGate($gate);
        }
    }

    #[Test]
    public function a_timer_without_screens_gives_way_to_the_default_gate(): void {
        $gate = $this->timerGate('page-test-empty-timer', []);
        try {
            $page = PageProbe::get('/gate/page-test-empty-timer', ajax: true);

            self::assertSame(200, $page->status, $page->body);
            self::assertSame('gate.screens.timer', $page->headers['X-Screen']);
        } finally {
            $this->deleteGate($gate);
        }
    }

    #[Test]
    public function a_default_gate_with_nothing_to_show_shows_the_statistics_of_the_day(): void {
        $default = GateType::getBySlug('default');
        self::assertNotNull($default);
        $idle = $default->getScreensForTrigger(ScreenTriggerType::DEFAULT)[0];
        $settings = $idle->getSettings();
        self::assertNotNull($settings);
        $idle->setSettings(new TimerSettings([], 60));
        self::assertTrue($idle->save());
        try {
            $page = PageProbe::get('/gate', ajax: true);

            self::assertSame(200, $page->status, $page->body);
            self::assertSame('gate.screens.idle.stats', $page->headers['X-Screen']);
        } finally {
            $idle->setSettings($settings);
            $idle->save();
        }
    }

    /** @param list<GateScreenModel> $children */
    private function timerGate(string $slug, array $children): GateType {
        $gate = new GateType();
        $gate->name = $slug;
        $gate->slug = $slug;
        self::assertTrue($gate->save());
        $model = GateScreenModel::createFromScreen($this->service('timer'));
        $model->setSettings(new TimerSettings($children, 60));
        $model->gate = $gate;
        self::assertTrue($model->save());
        return $gate;
    }

    private function deleteGate(GateType $gate): void {
        DB::delete(GateScreenModel::TABLE, ['id_gate = %i', $gate->id]);
        DB::delete(GateType::TABLE, ['id_gate = %i', $gate->id]);
    }

    private function service(string $key): GateScreen {
        $screen = App::getService('gate.screens.' . $key);
        self::assertInstanceOf(GateScreen::class, $screen);
        return $screen;
    }

    private function screen(string $screen): PageProbe {
        return PageProbe::get('/gate/' . GateTypes::slug($screen), ajax: true);
    }
}
