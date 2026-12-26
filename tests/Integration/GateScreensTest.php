<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Info;
use App\GameModels\Vest;
use App\Models\MusicMode;
use App\Models\System;
use App\Services\GameHighlight\GameHighlightService;
use DateTimeImmutable;
use Dom\Element;
use Generator;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Pages\GateTypes;
use Tests\Support\Pages\PageGolden;
use Tests\Support\Pages\PageProbe;
use Tests\Support\Pages\PageText;
use Tests\Support\Pages\PageWorld;
use Tests\Support\Pages\UsesPageWorld;

/**
 * Characterisation of the gate before its screens read from query services (LAC-32): every screen type with data (the
 * results screens of each game mode, the statistics and highlights of a day and a month), and which screen the gate of
 * an installation chooses for a loaded, running and finished game.
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:integration`.
 */
final class GateScreensTest extends TestCase
{
    use UsesPageWorld {
        tearDownAfterClass as destroyWorld;
    }

    /** The day three of the games were played on */
    private const string DAY = '2022-09-18';

    private static ?GateTypes $gates = null;

    /** @var list<int> Vests and music modes added for the screens to show */
    private static array $vests = [];

    /** @var list<int> */
    private static array $music = [];

    private static function games(): array {
        return [
            'tma'      => 'evo5-0504013-0953_archive-3-team-tma',
            'survival' => 'evo5-0504013-0954_archive-3-solo-survival',
            'bases'    => 'evo5-0504013-0957_archive-3-team-zakladny',
            'csgo'     => 'evo5-0504011-0026_archive-3-team-csgo',
            'evo6'     => 'evo6-0602022-fs-0589-01-t-dm-13-bm',
            'evo6-solo' => 'evo6-0602022-fs-0174-02-s-dm-bm',
        ];
    }

    public static function tearDownAfterClass(): void {
        self::$gates?->destroy();
        self::$gates = null;
        // Also what a set-up that failed half way left behind.
        foreach (self::$vests as $id) {
            DB::delete(Vest::TABLE, ['id_vest = %i', $id]);
        }
        foreach (self::$music as $id) {
            DB::delete(MusicMode::TABLE, ['id_music = %i', $id]);
        }
        if (self::$music !== []) {
            DB::delete(GameHighlightService::TABLE, ['DATE([datetime]) = %s', self::DAY]);
        }
        self::$vests = self::$music = [];
        self::destroyWorld();
    }

    protected function setUp(): void {
        parent::setUp();
        $this->world();
        if (self::$gates === null) {
            $this->furnish();
            self::$gates = GateTypes::create();
        }
        PageWorld::idleArena();
    }

    protected function tearDown(): void {
        PageWorld::idleArena();
        parent::tearDown();
    }

    public static function screens(): Generator {
        // Screen => game it is asked to show, queries today without a cache (as the tests run), queries of a poll today
        // with the application's cache, which the unified tables must not exceed
        $cases = [
            'vests'                       => ['tma', 12, 8],
            'timer'                       => [null, 36, 12],
            'image'                       => [null, 22, 12],
            'youtube'                     => [null, 22, 12],
            'music'                       => [null, 23, 12],
            'vest_gun_after_game'         => [null, 22, 12],
            'game_status'                 => ['tma', 11, 8],
            'live_game'                   => [null, 24, 12],
            'idle.stats'                  => [null, 36, 12],
            'idle.stats_cameras'          => [null, 36, 12],
            'idle.highlights'             => [null, 36, 12],
            'idle.highlights_cameras'     => [null, 36, 12],
            'idle.month.stats'            => [null, 35, 18],
            'idle.month.top_players'      => [null, 36, 12],
            'results.hidden'              => ['tma', 48, 9],
            'results.lasermaxx.rankable'  => ['tma', 49, 9],
            'results.lasermaxx.csgo'      => ['csgo', 11, 8],
            'results.lasermaxx.zakladny'  => ['bases', 11, 8],
            'results.lasermaxx.100naboju' => ['tma', 49, 9],
            'results.lasermaxx.survival'  => ['survival', 34, 8],
        ];
        foreach ($cases as $screen => [$game, $queries, $polled]) {
            yield $screen => [$screen, $game, $queries, $polled];
        }
    }

    #[Group('golden')]
    #[Test]
    #[DataProvider('screens')]
    public function a_screen_with_data_shows_what_it_showed(string $screen, ?string $game, int $queries, int $polled): void {
        PageGolden::page('gate/' . $screen, function () use ($screen, $game): array {
            $page = $this->screen($screen, $game);

            self::assertSame(200, $page->status, $page->body);
            // The timer shows its only child.
            self::assertSame('gate.screens.' . ($screen === 'timer' ? 'idle.stats' : $screen), $this->shown($page, $screen));
            return $this->world()->anonymise($this->text($page));
        });
    }

    #[Test]
    #[DataProvider('screens')]
    public function a_screen_with_data_runs_no_more_queries_than_today(string $screen, ?string $game, int $queries, int $polled): void {
        $page = $this->screen($screen, $game);

        self::assertSame(200, $page->status, $page->body);
        self::assertCount($queries, $page->queries, implode("\n", $page->queries));
    }

    #[Group('golden')]
    #[Test]
    #[DataProvider('screens')]
    public function a_polled_screen_costs_no_more_queries_than_today(string $screen, ?string $game, int $queries, int $polled): void {
        $page = $this->screen($screen, $game, warm: true);

        self::assertSame(200, $page->status, $page->body);
        self::assertPoll($polled, $page);
    }

    public static function resultsByMode(): Generator {
        yield 'team deathmatch on Evo6' => ['evo6-solo', 'gate.screens.results.lasermaxx.rankable'];
        yield 'results the console marked as hidden' => ['evo6', 'gate.screens.results.hidden'];
        yield 'T.M.A.' => ['tma', 'gate.screens.results.lasermaxx.rankable'];
        yield 'CSGO' => ['csgo', 'gate.screens.results.lasermaxx.csgo'];
        yield 'bases' => ['bases', 'gate.screens.results.lasermaxx.zakladny'];
        yield 'survival' => ['survival', 'gate.screens.results.lasermaxx.survival'];
    }

    #[Group('golden')]
    #[Test]
    #[DataProvider('resultsByMode')]
    public function the_results_screen_of_a_game_follows_its_mode(string $game, string $child): void {
        PageGolden::page('gate/results-' . $game, function () use ($game, $child): array {
            $page = $this->screen('results', $game);

            self::assertSame(200, $page->status, $page->body);
            // The screen of the mode names itself first, then the results screen that chose it.
            self::assertStringStartsWith($child . ' - ', $page->headers['X-Screen']);
            return $this->world()->anonymise($this->text($page));
        });
    }

    public static function dayScreens(): Generator {
        yield 'statistics of a day without games' => ['idle.stats', '?date=2022-09-19'];
        yield 'highlights of a day without games' => ['idle.highlights', '?date=2022-09-19'];
        yield 'statistics of a month without games' => ['idle.month.stats', '?date=2022-08-15'];
        yield 'top players of a month without games' => ['idle.month.top_players', '?date=2022-08-15'];
    }

    #[Group('golden')]
    #[Test]
    #[DataProvider('dayScreens')]
    public function a_statistics_screen_counts_only_the_games_of_its_day_or_month(string $screen, string $query): void {
        PageGolden::page('gate/no-games-' . $screen, function () use ($screen, $query): array {
            $page = PageProbe::get('/gate/' . GateTypes::slug($screen) . $query, ajax: true);

            self::assertSame(200, $page->status, $page->body);
            return PageText::lines($page->document->body);
        });
    }

    public static function states(): Generator {
        // State => screen the gate of an installation chooses, the trigger it names
        yield 'idle' => ['idle', 'gate.screens.timer', 'default'];
        yield 'a game loaded' => ['loaded', 'gate.screens.vests', 'game_loaded'];
        yield 'a game running, no live feed' => ['running', 'gate.screens.timer', 'default'];
        yield 'a game that ended two seconds ago still counts as running' => ['ending', 'gate.screens.timer', 'default'];
        yield 'a game just finished' => ['just-finished', 'gate.screens.vest_gun_after_game', 'game_ended'];
        yield 'a game finished a minute ago' => ['finished', 'gate.screens.results', 'game_ended'];
        yield 'a game finished five minutes ago' => ['long-finished', 'gate.screens.timer', 'default'];
        yield 'results asked for by the staff' => ['manual', 'gate.screens.results', 'results_manual'];
    }

    #[Group('golden')]
    #[Test]
    #[DataProvider('states')]
    public function the_default_gate_chooses_a_screen_by_the_state_of_the_game(
        string $state,
        string $screen,
        string $trigger,
    ): void {
        PageGolden::page('gate/state-' . $state, function () use ($state, $screen, $trigger): ?array {
            $page = $this->defaultGate($state);

            self::assertSame(200, $page->status, $page->body);
            self::assertStringEndsWith($screen, $page->headers['X-Screen']);
            self::assertStringEndsWith($trigger, $page->headers['X-Trigger']);
            // The idle screens rotate with the clock; the others show the game.
            return $screen === 'gate.screens.timer' ? null : $this->world()->anonymise(PageText::lines($page->document->body));
        });
    }

    #[Group('golden')]
    #[Test]
    public function a_game_loaded_too_long_ago_is_a_404_that_stays_small(): void {
        $game = $this->world()->game('tma');
        // Read the players before the game loses the times it was stored with.
        $game->players->getAll();
        $game->teams->getAll();
        $game->start = $game->end = null;
        $game->fileTime = new DateTimeImmutable('-400 seconds');
        Info::set('evo5-game-loaded', $game);
        Info::set('evo5-game-started', $game);

        // Writing a whole view of the game out would not end within the probe's memory
        $page = PageProbe::get('/api/game/loaded?system=evo5');

        self::assertSame(404, $page->status, substr($page->body, 0, 2000));
        self::assertLessThan(100_000, strlen($page->body));
        $games = json_decode($page->body, true, flags: JSON_THROW_ON_ERROR)['values']['games'];
        foreach (['started', 'loaded'] as $state) {
            // A view of a stored game is named by its code; a legacy object is answered as it always was
            self::assertSame($this->world()->code('tma'), PageGolden::unified() ? $games[$state] : $games[$state]['code'], $state);
        }
    }

    public static function stateQueries(): Generator {
        // Only the states that show the game: what the idle screens run depends on which one the clock picked.
        // The default gate has a live screen, so it asks for the active systems once (cached outside the tests).
        // Queries today without a cache, queries of a poll today with one
        yield 'a game loaded' => ['loaded', 17, 12];
        yield 'a game just finished' => ['just-finished', 30, 11];
        yield 'a game finished a minute ago' => ['finished', 42, 11];
        yield 'results asked for by the staff' => ['manual', 49, 9];
    }

    #[Test]
    #[DataProvider('stateQueries')]
    public function the_default_gate_of_a_game_runs_no_more_queries_than_today(string $state, int $queries, int $polled): void {
        $page = $this->defaultGate($state);

        self::assertSame(200, $page->status, $page->body);
        self::assertCount($queries, $page->queries, implode("\n", $page->queries));
    }

    #[Group('golden')]
    #[Test]
    #[DataProvider('stateQueries')]
    public function a_polled_default_gate_of_a_game_costs_no_more_queries_than_today(string $state, int $queries, int $polled): void {
        $page = $this->defaultGate($state, warm: true);

        self::assertSame(200, $page->status, $page->body);
        self::assertPoll($polled, $page);
    }

    /** The legacy run costs exactly what it did, the unified one no more. */
    private static function assertPoll(int $queries, PageProbe $page): void {
        if (PageGolden::unified()) {
            self::assertLessThanOrEqual($queries, count($page->queries), implode("\n", $page->queries));
        } else {
            self::assertCount($queries, $page->queries, implode("\n", $page->queries));
        }
    }

    private function defaultGate(string $state, bool $warm = false): PageProbe {
        $restore = $this->enter($state);
        try {
            return PageProbe::get('/gate', ajax: true, warm: $warm);
        } finally {
            $restore();
        }
    }

    private function screen(string $screen, ?string $game, bool $warm = false): PageProbe {
        if ($game !== null) {
            $this->showManually($game);
        }
        return PageProbe::get('/gate/' . GateTypes::slug($screen) . '?date=' . self::DAY, ajax: true, warm: $warm);
    }

    /** The screen that answered: a results screen names itself and the screen of the mode. */
    private function shown(PageProbe $page, string $screen): string {
        if ($screen === 'timer') {
            return str_contains($page->body, 'Výsledky dne') ? 'gate.screens.idle.stats' : '';
        }
        if (str_starts_with($screen, 'results')) {
            return str_contains($page->headers['X-Screen'], 'gate.screens.' . $screen) ? 'gate.screens.' . $screen : $page->headers['X-Screen'];
        }
        return $page->headers['X-Screen'];
    }

    /**
     * The text of a screen, without what the application leaves to chance: a screen of hidden results shows its players
     * in a random order and numbers them in it (they are listed here by name, without the numbers), and highlights of the
     * same rarity come in the order the database happens to return them (they are listed here by their text).
     *
     * @return list<string>
     */
    private function text(PageProbe $page): array {
        $this->orderEqualHighlights($page);
        $lines = PageText::lines($page->document->body);
        if ( ! str_contains($lines[0] ?? '', 'Výsledky jsou tajemství')) {
            return $lines;
        }
        $players = [];
        foreach ($page->document->querySelectorAll('section.players > *') as $player) {
            assert($player instanceof Element);
            $players[] = implode(' | ', array_slice(PageText::lines($player), 1));
        }
        sort($players);
        $teams = $page->document->querySelector('section.teams');
        return [$lines[0], ...$players, ...($teams === null ? [] : PageText::lines($teams))];
    }

    private function orderEqualHighlights(PageProbe $page): void {
        $highlights = [];
        foreach ($page->document->querySelectorAll('.highlights > .highlight') as $highlight) {
            assert($highlight instanceof Element);
            $highlights[] = [(int) $highlight->getAttribute('data-rarity'), implode(' ', PageText::lines($highlight)), $highlight];
        }
        $shown = array_column($highlights, 0);
        $rarest = $shown;
        rsort($rarest);
        self::assertSame($rarest, $shown, 'The rarest highlights come first');
        usort($highlights, static fn (array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);
        foreach ($highlights as [, , $highlight]) {
            $highlight->parentElement?->appendChild($highlight);
        }
    }

    /** As the staff's "show on the gate" button does. */
    private function showManually(string $name): void {
        $game = $this->world()->game($name);
        Info::set('gate-game', $game);
        Info::set('gate-time', time());
    }

    /**
     * Puts the arena into a state.
     *
     * @return callable(): void Takes the stored game back to what it was
     */
    private function enter(string $state): callable {
        $nothing = static function (): void {
        };
        if ($state === 'idle') {
            return $nothing;
        }
        if ($state === 'manual') {
            $this->showManually('tma');
            return $nothing;
        }
        if ($state === 'loaded' || $state === 'running') {
            $game = $this->world()->game('tma');
            // Read the players before the game loses the times it was stored with.
            $game->players->getAll();
            $game->teams->getAll();
            $game->end = null;
            $game->start = $state === 'running' ? new DateTimeImmutable('-1 minute') : null;
            $game->fileTime = new DateTimeImmutable();
            Info::set('evo5-game-' . ($state === 'running' ? 'started' : 'loaded'), $game);
            return $nothing;
        }
        $ago = match ($state) {
            // A game is finished only when the time after its end, set in the game, has passed.
            'ending'        => '-2 seconds',
            'just-finished' => '-10 seconds',
            'finished'      => '-1 minute',
            'long-finished' => '-5 minutes',
            default         => throw new RuntimeException('Unknown state ' . $state),
        };
        $code = $this->world()->code('tma');
        $end = DB::select('evo5_games', '[end]')->where('[code] = %s', $code)->fetchSingle(false);
        DB::update('evo5_games', ['end' => new DateTimeImmutable($ago)], ['code = %s', $code]);
        ModelRepository::clearInstances();
        return static function () use ($code, $end): void {
            DB::update('evo5_games', ['end' => $end], ['code = %s', $code]);
        };
    }

    /** Vests, music and highlights for the screens to show. */
    private function furnish(): void {
        foreach ([Vest::TABLE, MusicMode::TABLE] as $table) {
            if (DB::query('SELECT 1 FROM %n LIMIT 1', $table)->fetch(false) !== null) {
                self::markTestSkipped('The gate screens need a database without vests and music modes.');
            }
        }
        $system = System::get(1);
        for ($number = 1; $number <= 12; $number++) {
            $vest = new Vest();
            $vest->vestNum = (string) $number;
            $vest->system = $system;
            $vest->gridCol = ($number - 1) % 4 + 1;
            $vest->gridRow = intdiv($number - 1, 4) + 1;
            if ( ! $vest->save() || $vest->id === null) {
                throw new RuntimeException('Cannot save a vest');
            }
            self::$vests[] = $vest->id;
        }
        foreach (['Page test calm', 'Page test fast'] as $order => $name) {
            $music = new MusicMode();
            $music->name = $name;
            $music->order = $order;
            $music->fileName = 'page-test-' . $order . '.mp3';
            if ( ! $music->save() || $music->id === null) {
                throw new RuntimeException('Cannot save a music mode');
            }
            self::$music[] = $music->id;
        }
        foreach (['tma' => 0, 'survival' => 0, 'bases' => 1] as $name => $index) {
            DB::update('evo5_games', ['id_music' => self::$music[$index]], ['code = %s', $this->world()->code($name)]);
        }
        // Highlights are generated on the first request for them, as here.
        foreach (['tma', 'survival', 'bases'] as $name) {
            $response = PageProbe::get('/api/games/' . $this->world()->code($name) . '/highlights', prepare: true);
            self::assertSame(200, $response->status, $response->body);
        }
        ModelRepository::clearInstances();
    }
}
