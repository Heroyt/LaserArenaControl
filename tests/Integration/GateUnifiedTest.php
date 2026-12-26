<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Agent\Live\LiveGames;
use App\Core\Info;
use App\DataObjects\Highlights\GameHighlight;
use App\DataObjects\Highlights\HighlightCollection;
use App\DataObjects\Highlights\HighlightPlayer;
use App\DataObjects\Highlights\TrophyHighlight;
use App\Game\Application\GameMigration;
use App\Game\Application\GameMigrationOptions;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Application\View\GameView;
use App\Game\Application\View\GameViews;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\Game;
use App\Gate\Gate;
use App\Gate\GateGames;
use App\Services\FeatureConfig;
use App\Services\GameHighlight\GameHighlightService;
use App\Services\LaserLiga\LigaApi;
use DateTimeImmutable;
use Dibi\Event;
use GuzzleHttp\Psr7\Response;
use Lsr\Caching\Cache;
use Lsr\Core\App;
use Lsr\Core\Config;
use Lsr\Db\DB;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\NoLegacyModeMapping;
use Lsr\Orm\ModelRepository;
use Nette\Caching\Cache as NetteCache;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\InProcessClient;
use Tests\Support\Pages\UsesPageWorld;

/**
 * The gate over the unified tables: its highlights say what they say over the legacy tables, what it stores for a game
 * stays readable, and finding the game to show costs no more than it does today. The games are migrated without
 * recalculation in a transaction that is rolled back.
 */
final class GateUnifiedTest extends TestCase
{
    use UsesPageWorld;

    private const array LANGUAGES = ['cs_CZ', 'en_US', 'de_DE', 'fr_FR', 'sk_SK', 'es_ES', 'uk_UA'];

    private static function games(): array {
        $games = [];
        foreach ([
            'evo5-0504006-0616_archive-3-team-tma',
            'evo5-0504010-0086_archive-3-team-csgo',
            'evo5-0504006-0619_archive-3-team-apokalypsa',
            'evo5-0504013-0954_archive-3-solo-survival',
            'evo5-0504013-0957_archive-3-team-zakladny',
            'evo5-0504013-pardubice-0154-1-dm',
            'evo6-0602022-fs-0174-02-s-dm-bm',
            'evo6-0602022-fs-0589-01-t-dm-13-bm',
            'evo6-0602022-fs-0755-08-barvicky',
        ] as $fixture) {
            $games[$fixture] = $fixture;
        }
        return $games;
    }

    protected function setUp(): void {
        parent::setUp();
        $this->world();
        DB::getConnection()->begin();
        // A registered player, and two players of a team under one name: the gate shows such people as one
        DB::insert('players', ['code' => '1-GATE1', 'nickname' => 'Gate', 'email' => 'gate@example.com', 'rank' => 100]);
        DB::update('evo5_players', ['id_user' => DB::getInsertId()], ['[vest] = 1 AND [id_game] IN %in', $this->legacyIds('evo5')]);
        DB::update('evo6_players', ['name' => 'Twin'], ['[vest] IN (1, 2) AND [id_game] IN %in', $this->legacyIds('evo6')]);
        DB::delete('games', ['1 = 1']);
        DB::delete(GameHighlightService::TABLE, ['[code] IN %in', $this->codes()]);
        $migration = App::getServiceByType(GameMigration::class);
        self::assertNotNull($migration);
        $options = new GameMigrationOptions(new NoLegacyModeMapping(), write: true, recalculate: false);
        foreach ([System::Evo5, System::Evo6] as $system) {
            $migration->backfill($migration->source($system), $options);
        }
        self::clearCaches();
    }

    protected function tearDown(): void {
        $this->switchTables(false);
        App::getInstance()->translations->setLang('cs_CZ');
        DB::getConnection()->rollback();
        self::clearCaches();
        parent::tearDown();
    }

    #[Test]
    public function highlights_of_a_game_are_the_same_texts_from_either_tables_in_every_language(): void {
        $trophies = 0;
        $highlights = 0;
        foreach (self::LANGUAGES as $language) {
            App::getInstance()->translations->setLang($language);
            foreach (array_keys(self::games()) as $name) {
                $code = $this->world()->code($name);
                $legacy = $this->generated($this->legacyGame($code));
                $unified = $this->generated($this->view($code));

                self::assertSame($legacy, $unified, $name . ' ' . $language);
                $highlights += count($legacy['highlights']);
                $trophies += count(array_filter($legacy['highlights'], static fn (array $highlight): bool => $highlight['type'] === 'trophy'));
            }
        }

        self::assertGreaterThan(0, $trophies);
        self::assertGreaterThan($trophies, $highlights);
    }

    #[Test]
    public function highlights_stored_from_the_legacy_tables_are_read_over_the_unified_ones(): void {
        foreach (array_keys(self::games()) as $name) {
            $code = $this->world()->code($name);
            $legacy = $this->described($this->service()->getHighlightsForGame($this->legacyGame($code), false));
            self::clearCaches();

            $queries = [];
            $connection = DB::getConnection()->connection;
            $connection->onEvent[] = static function (Event $event) use (&$queries): void {
                $queries[] = $event->sql;
            };
            $read = $this->described($this->service()->getHighlightsForGame($this->view($code), false));
            array_pop($connection->onEvent);

            // Rows of one game come back in no particular order
            self::assertEqualsCanonicalizing($legacy, $read, $name);
            self::assertSame([], preg_grep('/evo[56]_(games|players|teams|hits)/', $queries), $name);
        }
    }

    #[Test]
    public function a_highlight_stored_with_a_player_model_that_is_gone_is_still_read(): void {
        $code = $this->world()->code('evo5-0504013-0957_archive-3-team-zakladny');
        $game = $this->legacyGame($code);
        $this->service()->getHighlightsForGame($game, false);
        $row = DB::select(GameHighlightService::TABLE, '*')->where('[code] = %s AND [type] = %s', $code, 'trophy')->fetch(cache: false);
        self::assertNotNull($row);
        $stored = (string) base64_decode((string) $row->object, true);
        // As after the change-over, when the legacy models are removed: none of their classes is there
        self::assertStringContainsString('App\\GameModels\\Game\\', $stored);
        DB::update(
            GameHighlightService::TABLE,
            ['object' => base64_encode(str_replace('App\\GameModels\\Game\\', 'App\\GameModels\\Gone\\', $stored))],
            ['[id_highlight] = %i', $row->id_highlight],
        );
        self::clearCaches();

        $read = array_values(array_filter(
            $this->service()->getHighlightsDataForDay($game->start),
            static fn ($highlight): bool => $highlight->code === $code && $highlight->description === $row->description,
        ));

        self::assertCount(1, $read);
        $object = $read[0]->object;
        self::assertInstanceOf(TrophyHighlight::class, $object);
        self::assertInstanceOf(HighlightPlayer::class, $object->player);
        self::assertSame($object->getDescription(), $row->description);
        self::assertNotSame($read[0]->type->getIcon(), $read[0]->getIcon());
    }

    #[Test]
    public function a_trophy_of_laserliga_for_a_player_the_game_lacks_is_left_out(): void {
        $code = $this->world()->code('evo5-0504006-0616_archive-3-team-tma');
        DB::update('games', ['synced_at' => new DateTimeImmutable()], ['[code] = %s', $code]);
        DB::delete(GameHighlightService::TABLE, ['[code] = %s', $code]);
        self::clearCaches();
        $view = $this->view($code);
        $vest = $view->players->first()?->vest;
        $trophy = static fn (int $vest): array => [
            'type' => 'trophy', 'score' => 100, 'value' => 'zero-deaths', 'description' => '',
            'player' => ['vest' => $vest, 'name' => 'Sent by LaserLiga'],
        ];
        $api = self::createStub(LigaApi::class);
        $api->method('get')->willReturn(new Response(200, [], json_encode([$trophy(99), $trophy((int) $vest)], JSON_THROW_ON_ERROR)));
        $features = self::createStub(FeatureConfig::class);
        $features->method('isFeatureEnabled')->willReturn(true);
        $cache = App::getService('cache');
        self::assertInstanceOf(Cache::class, $cache);

        $highlights = new GameHighlightService([], $cache, $api, $features)->getHighlightsForGame($view, false);

        self::assertSame([$vest], array_map(static fn (array $data): int => $data['player']['vest'], $this->described($highlights)));
    }

    #[Test]
    public function a_game_shown_or_loaded_on_the_gate_is_stored_by_its_code(): void {
        $this->switchTables(true);
        $view = $this->view($this->world()->code('evo5-0504006-0616_archive-3-team-tma'));

        $response = InProcessClient::send('POST', '/gate/set/evo5', json_encode(['game' => $view->id], JSON_THROW_ON_ERROR));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['code' => $view->code, 'loaded' => null], Info::get('gate-game', useCache: false));
        $shown = $this->gate(true)->getActiveGame();
        self::assertInstanceOf(GameView::class, $shown);
        self::assertSame($view->code, $shown->code);
        self::assertTrue($shown->getMeta()[Gate::MANUAL_RESULTS_GAME_META] ?? false);
        self::assertSame(Info::get('gate-time', useCache: false), $shown->end?->getTimestamp());
        $info = InProcessClient::send('GET', '/api/game/gate');
        self::assertSame(200, $info->getStatusCode(), (string) $info->getBody());
        self::assertSame(count($view->players), json_decode((string) $info->getBody(), true)['playerCount']);

        $response = InProcessClient::send('POST', '/gate/set/evo6', json_encode(['game' => $view->id], JSON_THROW_ON_ERROR));
        self::assertSame(404, $response->getStatusCode(), 'a game of another system');

        $response = InProcessClient::send('POST', '/gate/loaded/evo5', json_encode(['game' => $view->id], JSON_THROW_ON_ERROR));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $loaded = $this->gate(true)->getActiveGame('evo5');
        // The game that ended last gives way only to a later loaded one, and all these ended long ago
        self::assertInstanceOf(GameView::class, $loaded);
        self::assertSame($view->code, $loaded->code);
        self::assertNull($loaded->start);
        self::assertFalse($loaded->isStarted());
        self::assertFalse($loaded->isFinished());
        self::assertEqualsWithDelta(time(), $loaded->fileTime?->getTimestamp(), 5);

        $info = InProcessClient::send('GET', '/api/game/loaded?system=evo5');
        self::assertSame(200, $info->getStatusCode(), (string) $info->getBody());
        $data = json_decode((string) $info->getBody(), true);
        self::assertSame($view->code, $data['game']['code']);
        self::assertNull($data['game']['start']);
        self::assertNull($data['startTime']);
        self::assertFalse($data['started']);

        $response = InProcessClient::send('POST', '/gate/set/evo5', '{"game":"last"}');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $last = $this->gateGames()->lastFinished(['evo5']);
        self::assertSame(['code' => $last?->code, 'loaded' => null], Info::get('gate-game', useCache: false));
    }

    #[Test]
    public function a_state_stored_before_the_change_over_never_breaks_a_gate(): void {
        $this->switchTables(true);
        $code = $this->world()->code('evo5-0504006-0616_archive-3-team-tma');
        $legacy = $this->legacyGame($code);
        $legacy->players->getAll();
        $last = $this->gateGames()->lastFinished(['evo5', 'evo6']);
        self::assertNotNull($last);
        Info::set('gate-time', time());

        // As the gate stored a game before: the whole object. The same game is shown from the unified tables.
        Info::set('gate-game', $legacy);
        $shown = $this->gate(true)->getActiveGame();
        self::assertInstanceOf(GameView::class, $shown);
        self::assertSame($code, $shown->code);

        $loaded = clone $legacy;
        $loaded->start = $loaded->end = null;
        $view = $this->gateGames()->fromState($loaded);
        self::assertInstanceOf(GameView::class, $view);
        self::assertNull($view->start);

        // A game of a result file is in no table: it stays what it is.
        $file = clone $legacy;
        $file->id = null;
        self::assertSame($file, $this->gateGames()->fromState($file));

        $stored = (string) igbinary_serialize($legacy);
        $class = 'App\\GameModels\\Game\\Lasermaxx\\Evo5\\Game';
        $gone = 'App\\GameModels\\Game\\Lasermaxx\\Evo5\\Gxme';
        self::assertStringContainsString($class, $stored);
        foreach ([
            'a model that is gone' => str_replace($class, $gone, $stored),
            'a number'             => igbinary_serialize(5),
            'an unknown code'      => igbinary_serialize(GateGames::reference('g0000000000000')),
        ] as $what => $bytes) {
            DB::delete(Info::TABLE, ['[key] = %s', 'gate-game']);
            DB::insert(Info::TABLE, ['key' => 'gate-game', 'value%bin' => $bytes]);
            self::clearCaches();

            $shown = $this->gate(true)->getActiveGame();
            self::assertInstanceOf(GameView::class, $shown, $what);
            self::assertSame($last->code, $shown->code, $what);
        }
    }

    #[Test]
    public function an_idle_gate_finds_its_game_with_no_more_queries_than_today(): void {
        $today = $this->pollQueries($this->gate(false));
        $unified = $this->pollQueries($this->gate(true));

        self::assertLessThanOrEqual($today, $unified);
    }

    /** The queries of a poll of the gate that follows another one, with what the first one cached. */
    private function pollQueries(Gate $gate): int {
        self::assertNotNull($gate->getActiveGame());
        ModelRepository::clearInstances();
        Info::clearStaticCache();

        $queries = 0;
        $connection = DB::getConnection()->connection;
        $connection->onEvent[] = static function () use (&$queries): void {
            $queries++;
        };
        $gate->getActiveGame();
        array_pop($connection->onEvent);
        ModelRepository::clearInstances();

        return $queries;
    }

    private function gate(bool $unified): Gate {
        $config = App::getServiceByType(Config::class);
        $live = App::getServiceByType(LiveGames::class);
        self::assertNotNull($config);
        self::assertNotNull($live);
        return new Gate($config, $live, new UnifiedGamesSwitch($unified), $this->gateGames());
    }

    private function gateGames(): GateGames {
        $games = App::getServiceByType(GateGames::class);
        self::assertNotNull($games);
        return $games;
    }

    /** For requests sent through the application: what reads the switch is created again. */
    private function switchTables(bool $unified): void {
        $container = App::getContainer();
        foreach ($container->findByType(UnifiedGamesSwitch::class) as $name) {
            $container->removeService($name);
            $container->addService($name, new UnifiedGamesSwitch($unified));
        }
        foreach (['App\\Gate\\Gate', 'App\\Http\\Controllers\\Gate\\GateController', 'App\\Http\\Controllers\\Api\\GameHelpers'] as $class) {
            foreach ($container->findByType($class) as $name) {
                $container->removeService($name);
            }
        }
    }

    private function service(): GameHighlightService {
        // A new one each time: it remembers the players of the games it has seen
        $service = App::getContainer()->createService('gameHighlight');
        self::assertInstanceOf(GameHighlightService::class, $service);
        return $service;
    }

    /**
     * The highlights of a game without any stored: what they say and what is stored of them.
     *
     * @return array{highlights:list<array<string,mixed>>,rows:list<array<string,mixed>>}
     * @phpstan-ignore missingType.generics
     */
    private function generated(Game|GameView $game): array {
        DB::delete(GameHighlightService::TABLE, ['[code] = %s', $game->code]);
        self::clearCaches();
        $highlights = $this->service()->getHighlightsForGame($game, false);
        $rows = DB::select(GameHighlightService::TABLE, '[datetime], [rarity], [type], [description], [players]')
            ->where('[code] = %s', $game->code)
            ->orderBy('[type], [description]')
            ->fetchAll(cache: false);

        return [
            'highlights' => $this->described($highlights),
            'rows'       => array_values(array_map(static fn (object $row): array => array_map(strval(...), (array) $row->toArray()), $rows)),
        ];
    }

    /** @return list<array<string,mixed>> */
    private function described(HighlightCollection $highlights): array {
        return array_values(array_map(
            static function (GameHighlight $highlight): array {
                $data = $highlight->jsonSerialize();
                $data['type'] = $highlight->type->value;
                return $data;
            },
            $highlights->getAll(),
        ));
    }

    /** @phpstan-ignore missingType.generics */
    private function legacyGame(string $code): Game {
        ModelRepository::clearInstances();
        $game = GameFactory::getByCode($code);
        self::assertNotNull($game);
        return $game;
    }

    private function view(string $code): GameView {
        $views = App::getServiceByType(GameViews::class);
        self::assertNotNull($views);
        $view = $views->byCode($code);
        self::assertNotNull($view);
        return $view;
    }

    /** @return list<string> */
    private function codes(): array {
        return array_map(fn (string $name): string => $this->world()->code($name), array_keys(self::games()));
    }

    /** @return list<int> Ids of the games of a system in this test */
    private function legacyIds(string $system): array {
        return array_map(
            intval(...),
            array_values(DB::select($system . '_games', '[id_game]')->where('[code] IN %in', $this->codes())->fetchPairs(cache: false)),
        );
    }

    private static function clearCaches(): void {
        $cache = App::getService('cache');
        assert($cache instanceof Cache);
        $cache->clean([NetteCache::All => true]);
        Info::clearStaticCache();
        ModelRepository::clearInstances();
    }
}
