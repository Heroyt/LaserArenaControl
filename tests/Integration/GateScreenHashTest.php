<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveEventIntake;
use App\Agent\Live\LiveGames;
use App\Core\App;
use App\DataObjects\Highlights\GameHighlightType;
use App\DataObjects\Highlights\HighlightDto;
use App\DataObjects\Image;
use App\GameModels\Game\Game;
use App\GameModels\Game\Lasermaxx\Evo5\Player;
use App\GameModels\Vest;
use App\Gate\Screens\DayStats\GeneralStatsScreen;
use App\Gate\Screens\DayStats\HighlightsScreen;
use App\Gate\Screens\DayStats\WithRtsp\GeneralStatsWithRtspScreen;
use App\Gate\Screens\DayStats\WithRtsp\HighlightsWithRtspScreen;
use App\Gate\Screens\GameStatusScreen;
use App\Gate\Screens\GateScreen;
use App\Gate\Screens\ImageScreen;
use App\Gate\Screens\LiveGameScreen;
use App\Gate\Screens\MonthStats\GeneralStatsScreen as MonthStatsScreen;
use App\Gate\Screens\MonthStats\TopPlayersScreen;
use App\Gate\Screens\RtspScreen;
use App\Gate\Screens\VestsScreen;
use App\Gate\Screens\YoutubeScreen;
use App\Gate\Settings\ImageSettings;
use App\Gate\Settings\RtspSettings;
use App\Gate\Settings\YoutubeSettings;
use App\Gate\Widgets\GeneralStats;
use App\Gate\Widgets\Highlights;
use App\Gate\Widgets\MusicCount;
use App\Gate\Widgets\TopPlayerSkills;
use App\Models\MusicMode;
use App\Models\System;
use App\Services\GameHighlight\GameHighlightService;
use Closure;
use DateTimeImmutable;
use Lsr\Caching\Cache;
use Lsr\Core\Requests\Request;
use Lsr\Core\Templating\Latte;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Tests\Support\Agent\FixedLiveSystemDirectory;
use Tests\Support\Agent\InMemoryLiveStateStore;
use Tests\Support\InProcessLiveEventPublisher;
use Tests\Support\Pages\UsesPageWorld;

/**
 * The gate keeps a screen it already shows when the new one has the same `data-hash`: every screen's hash has to change
 * with anything the screen draws, and with nothing else, or the screen is swapped on every reload.
 */
#[AllowMockObjectsWithoutExpectations]
final class GateScreenHashTest extends TestCase
{
    use UsesPageWorld;

    private const string DAY = '2022-09-18';

    /** @var list<int> */
    private array $vests = [];

    private static function games(): array {
        return [
            'tma'      => 'evo5-0504013-0953_archive-3-team-tma',
            'survival' => 'evo5-0504013-0954_archive-3-solo-survival',
        ];
    }

    protected function setUp(): void {
        parent::setUp();
        $this->world();
        $request = new ServerRequest('GET', '/gate?date=' . self::DAY);
        App::getInstance()->setRequest(new Request($request->withQueryParams(['date' => self::DAY])));
    }

    protected function tearDown(): void {
        foreach ($this->vests as $id) {
            DB::delete(Vest::TABLE, ['id_vest = %i', $id]);
        }
        $this->vests = [];
        ModelRepository::clearInstances();
        parent::tearDown();
    }

    #[Test]
    public function the_game_status_follows_the_players_and_their_teams(): void {
        $game = $this->world()->game('tma');
        $screen = fn (): GateScreen => $this->screen(GameStatusScreen::class)->setGame($game);
        $before = $this->unchanged($screen);

        $player = $game->players->first();
        self::assertNotNull($player);
        $this->moveToAnotherTeam($game, $player);
        $recoloured = $this->hash($screen());
        self::assertNotSame($before, $recoloured, 'a player in another team');

        $player->name .= ' II';
        self::assertNotSame($recoloured, $this->hash($screen()), 'another name');
    }

    #[Test]
    public function the_vests_follow_the_players_and_the_places_of_the_vests(): void {
        $vest = $this->vest(1, 1);
        $this->vest(2, 2);
        $game = $this->world()->game('tma');
        $screen = fn (): GateScreen => $this->screen(VestsScreen::class)->setGame($game);
        $before = $this->unchanged($screen);

        $player = $game->players->first();
        self::assertNotNull($player);
        $this->moveToAnotherTeam($game, $player);
        $recoloured = $this->hash($screen());
        self::assertNotSame($before, $recoloured, 'a player in another team');

        DB::update(Vest::TABLE, ['grid_col' => 3], ['id_vest = %i', $vest]);
        ModelRepository::clearInstances();
        self::assertNotSame($recoloured, $this->hash($screen()), 'a vest moved in the arena');
    }

    #[Test]
    public function the_day_s_statistics_follow_their_counts(): void {
        $hits = 10;
        $screen = function () use (&$hits): GateScreen {
            return new GeneralStatsScreen($this->latte(), $this->generalStats($hits), $this->cache());
        };
        $before = $this->unchanged($screen);

        $hits = 11;
        self::assertNotSame($before, $this->hash($screen()), 'another count of hits of the best hitter');

        $hits = 10;
        App::getInstance()->translations->setLang('en_US');
        try {
            self::assertNotSame($before, $this->hash($screen()), 'another language');
        } finally {
            App::getInstance()->translations->setLang('cs_CZ');
        }
    }

    #[Test]
    public function the_day_s_statistics_with_cameras_follow_the_counts_and_the_cameras(): void {
        $hits = 10;
        $streams = ['https://camera.test/1.m3u8'];
        $screen = function () use (&$hits, &$streams): GateScreen {
            return new GeneralStatsWithRtspScreen($this->latte(), $this->generalStats($hits), $this->cache())
                ->setSettings(new RtspSettings($streams));
        };
        $before = $this->unchanged($screen);

        $streams[] = 'https://camera.test/2.m3u8';
        $another = $this->hash($screen());
        self::assertNotSame($before, $another, 'another camera');

        $hits = 11;
        self::assertNotSame($another, $this->hash($screen()), 'another count');
    }

    #[Test]
    public function the_highlights_follow_the_highlights_the_music_and_the_best_players(): void {
        $drawn = ['highlight' => 'Kuba', 'music' => 'Calm', 'skill' => 100];
        $screen = function () use (&$drawn): GateScreen {
            return new HighlightsScreen($this->latte(), ...$this->highlightWidgets($drawn), cache: $this->cache());
        };
        $before = $this->unchanged($screen);

        foreach (['highlight' => 'Ondra', 'music' => 'Calm II', 'skill' => 101] as $key => $value) {
            $last = $drawn[$key];
            $drawn[$key] = $value;
            self::assertNotSame($before, $this->hash($screen()), 'another ' . $key);
            $drawn[$key] = $last;
        }
    }

    #[Test]
    public function the_highlights_with_cameras_follow_the_cameras_too(): void {
        $drawn = ['highlight' => 'Kuba', 'music' => 'Calm', 'skill' => 100];
        $max = 9;
        $screen = function () use ($drawn, &$max): GateScreen {
            return new HighlightsWithRtspScreen($this->latte(), ...$this->highlightWidgets($drawn), cache: $this->cache())
                ->setSettings(new RtspSettings(['https://camera.test/1.m3u8', 'https://camera.test/2.m3u8'], $max));
        };
        $before = $this->unchanged($screen);

        $max = 1;
        self::assertNotSame($before, $this->hash($screen()), 'fewer cameras at once');
    }

    #[Test]
    public function the_month_s_statistics_follow_the_players(): void {
        $screen = fn (): GateScreen => $this->screen(MonthStatsScreen::class);
        $before = $this->unchanged($screen);

        $this->withPlayersRenamed(fn () => self::assertNotSame($before, $this->hash($screen()), 'another name'));
    }

    #[Test]
    public function the_month_s_best_players_follow_their_names_and_the_games_they_played(): void {
        $screen = fn (): GateScreen => $this->screen(TopPlayersScreen::class);
        $before = $this->unchanged($screen);
        $this->withPlayersRenamed(fn () => self::assertNotSame($before, $this->hash($screen()), 'another name'));

        // The same name with the same best score, once from one game and once from another: only its time differs.
        $best = fn (string $game): string => $this->withBestScorer($game, fn (): string => $this->hash($screen()));
        self::assertNotSame($best('tma'), $best('survival'), 'a game of another time');
    }

    #[Test]
    public function the_cameras_follow_their_settings(): void {
        $max = 9;
        $screen = function () use (&$max): GateScreen {
            return $this->screen(RtspScreen::class)->setSettings(new RtspSettings(['https://camera.test/1.m3u8'], $max));
        };
        $before = $this->unchanged($screen);

        $max = 4;
        self::assertNotSame($before, $this->hash($screen()));
    }

    #[Test]
    public function the_video_follows_its_address(): void {
        $url = 'https://www.youtube.com/embed/one';
        $screen = function () use (&$url): GateScreen {
            return $this->screen(YoutubeScreen::class)->setSettings(new YoutubeSettings($url));
        };
        $before = $this->unchanged($screen);

        $url = 'https://www.youtube.com/embed/two';
        self::assertNotSame($before, $this->hash($screen()));
    }

    #[Test]
    public function the_image_follows_its_file(): void {
        $file = ROOT . 'temp/gate-hash-test.jpg';
        $picture = imagecreatetruecolor(4, 4);
        self::assertNotFalse($picture);
        imagejpeg($picture, $file);
        try {
            $screen = fn (): GateScreen => $this->screen(ImageScreen::class)->setSettings(new ImageSettings(new Image($file)));
            $before = $this->unchanged($screen);

            // The same name uploaded again.
            touch($file, time() + 60);
            clearstatcache();
            self::assertNotSame($before, $this->hash($screen()));
        } finally {
            foreach (glob(ROOT . 'temp/{,optimized/}gate-hash-test*', GLOB_BRACE) ?: [] as $left) {
                unlink($left);
            }
        }
    }

    #[Test]
    public function the_live_screen_follows_the_game_it_shows(): void {
        $clock = new MockClock('2026-12-22 19:00:00', 'Europe/Prague');
        $store = new InMemoryLiveStateStore();
        $systems = new FixedLiveSystemDirectory([1 => 'evo5']);
        $intake = new LiveEventIntake(
            $store,
            new InProcessLiveEventPublisher(),
            $clock,
            new LockFactory(new InMemoryStore()),
            systems: $systems,
        );
        $play = static fn (int $seq, int $game) => $intake->accept(
            1,
            'run',
            [new LiveEvent($seq, 'phase', ['phase' => 'playing'], null, $game, sprintf('%04d.game', $game))],
        );
        $screen = fn (): GateScreen => new LiveGameScreen($this->latte(), new LiveGames($store, $systems, $clock))
            ->setSystems(['evo5']);
        $play(1, 1);
        $before = $this->unchanged($screen);

        $play(2, 2);
        self::assertNotSame($before, $this->hash($screen()), 'the next game');
    }

    /** As when the players are sorted into teams anew before a start. */
    private function moveToAnotherTeam(Game $game, object $player): void {
        foreach ($game->teams as $team) {
            if ($team->color !== $player->color) {
                $player->team = $team;
                return;
            }
        }
        self::fail('The game has one team');
    }

    /**
     * The hash of a screen that draws the same, a second later: the same.
     *
     * @param Closure(): GateScreen $screen
     */
    private function unchanged(Closure $screen): string {
        $first = $this->hash($screen());
        sleep(1);
        self::assertSame($first, $this->hash($screen()), 'nothing changed');
        return $first;
    }

    private function hash(GateScreen $screen): string {
        $body = (string) $screen->run()->getBody();
        self::assertSame(1, preg_match('/data-hash="([^"]+)"/', $body, $match), 'The screen says no hash');
        return $match[1];
    }

    /**
     * A fresh instance of the screen as the gate gets it: the service keeps what the last run gave its template.
     *
     * @param class-string<GateScreen> $class
     */
    private function screen(string $class): GateScreen {
        $service = App::getService($class::getDiKey());
        self::assertInstanceOf($class, $service);
        return clone $service;
    }

    private function latte(): Latte {
        return App::getServiceByType(Latte::class) ?? self::fail('No Latte');
    }

    private function cache(): Cache {
        return App::getServiceByType(Cache::class) ?? self::fail('No cache');
    }

    private function vest(int $number, int $column): int {
        $system = System::get(1);
        $vest = new Vest();
        $vest->system = $system;
        $vest->vestNum = (string) $number;
        $vest->gridCol = $column;
        $vest->gridRow = 1;
        self::assertTrue($vest->save());
        self::assertNotNull($vest->id);
        return $this->vests[] = $vest->id;
    }

    private function generalStats(int $hits): GeneralStats {
        $player = new Player();
        $player->name = 'Kuba';
        $player->score = 500;
        $player->shots = 100;
        $player->hits = $hits;
        $player->deaths = 3;
        $player->accuracy = 20;
        $stats = $this->createPartialMock(GeneralStats::class, ['getData']);
        $stats->method('getData')->willReturn([
            'gameCount'   => 2,
            'teamCount'   => 2,
            'playerCount' => 8,
            'topScores'   => [$player],
            'topShots'    => $player,
            'topHits'     => $player,
            'topDeaths'   => $player,
            'topAccuracy' => $player,
        ]);
        return $stats;
    }

    /**
     * @param array{highlight: string, music: string, skill: int} $drawn
     *
     * @return array{Highlights, MusicCount, TopPlayerSkills}
     */
    private function highlightWidgets(array $drawn): array {
        $service = $this->createStub(GameHighlightService::class);
        $service->method('getHighlightsDataForDay')->willReturn([
            new HighlightDto('code', new DateTimeImmutable(self::DAY . ' 18:00'), 100, GameHighlightType::OTHER, $drawn['highlight']),
        ]);
        $mode = new MusicMode();
        $mode->name = $drawn['music'];
        $music = $this->createPartialMock(MusicCount::class, ['getData', 'getGameIds']);
        $music->method('getData')->willReturn(['musicCounts' => [1 => 3], 'musicModes' => [1 => $mode]]);
        $music->method('getGameIds')->willReturn([]);
        $player = new Player();
        $player->name = 'Kuba';
        $player->skill = $drawn['skill'];
        $skills = $this->createPartialMock(TopPlayerSkills::class, ['getData']);
        $skills->method('getData')->willReturn(['topPlayers' => [$player]]);
        return [new Highlights($service), $music, $skills];
    }

    /**
     * Runs with a player of a game holding the best score of the month under one name.
     *
     * @param Closure(): string $run
     */
    private function withBestScorer(string $name, Closure $run): string {
        $game = DB::select('evo5_games', '[id_game]')->where('[code] = %s', $this->world()->code($name))->fetchSingle(false);
        $player = DB::select('evo5_players', '[id_player], [name], [score]')->where('[id_game] = %i', $game)->orderBy('[id_player]')->fetch(false);
        self::assertNotNull($player);
        DB::update('evo5_players', ['name' => 'Best', 'score' => 999_999], ['id_player = %i', $player->id_player]);
        ModelRepository::clearInstances();
        try {
            return $run();
        } finally {
            DB::update('evo5_players', ['name' => $player->name, 'score' => $player->score], ['id_player = %i', $player->id_player]);
            ModelRepository::clearInstances();
        }
    }

    /** @param Closure(): void $check */
    private function withPlayersRenamed(Closure $check): void {
        $code = $this->world()->code('tma');
        $game = DB::select('evo5_games', '[id_game]')->where('[code] = %s', $code)->fetchSingle(false);
        $names = DB::select('evo5_players', '[id_player], [name]')->where('[id_game] = %i', $game)->fetchPairs('id_player', 'name', cache: false);
        foreach ($names as $id => $name) {
            DB::update('evo5_players', ['name' => $name . ' II'], ['id_player = %i', $id]);
        }
        ModelRepository::clearInstances();
        try {
            $check();
        } finally {
            foreach ($names as $id => $name) {
                DB::update('evo5_players', ['name' => $name], ['id_player = %i', $id]);
            }
            ModelRepository::clearInstances();
        }
    }
}
