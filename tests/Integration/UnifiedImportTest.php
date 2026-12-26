<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Arena\Tables\Services\TableGameLinkSync;
use App\Core\App;
use App\Core\Extensions\GameDataExtensionInterface;
use App\Core\Info;
use App\CQRS\CommandHandlers\AssignGameModeCommandHandler;
use App\CQRS\CommandHandlers\ImportResultFileCommandHandler;
use App\CQRS\Commands\AssignGameModeCommand;
use App\CQRS\Commands\ImportResultFileCommand;
use App\DataObjects\Import\ImportResultFileCommandResult;
use App\DataObjects\Import\ResultFileImportStatus;
use App\Game\Application\GameMigration;
use App\Game\Application\GameMigrationOptions;
use App\Game\Application\LegacyFormat\SentAtImport;
use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameIndex;
use App\Game\Application\Query\GameReader;
use App\Game\Application\Query\GameStatistics;
use App\Game\Application\Query\PlayerValue;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Application\UnifiedImport;
use App\Game\Application\View\GameViews;
use App\Game\Application\View\PlayerView;
use App\Game\Infrastructure\DibiLoadSnapshots;
use App\Game\Infrastructure\DibiModeNumbers;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\Game;
use App\GameModels\Game\PrintStyle;
use App\Gate\GateGames;
use App\Gate\Widgets\StandingPlayers;
use App\Services\GotenbergService;
use App\Services\ImportService;
use App\Services\LaserLiga\Outbox\OutboxRepository;
use App\Services\LaserLiga\StoredGameSender;
use App\Services\ResultFileImporter;
use App\Services\ResultFileImportFinalizer;
use App\Services\ResultFileImportStateRepository;
use App\Services\ResultFileRewriteCheck;
use App\Services\ResultFileVersionFactory;
use App\Services\ResultPrintService;
use App\Services\ResultsPrecacheService;
use App\Tasks\GameHighlightsTask;
use App\Tasks\Payloads\GameHighlightsPayload;
use Closure;
use DateTimeImmutable;
use Dibi\Connection;
use GuzzleHttp\Psr7\Response;
use Lsr\Caching\Cache;
use Lsr\Core\Config;
use Lsr\Core\Requests\Dto\SuccessResponse;
use Lsr\CQRS\CommandBus;
use Lsr\Db\DB;
use Lsr\LgDomain\Db\DibiGameSnapshots;
use Lsr\LgDomain\Game\Stats\LaserMaxxPlayerStats;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\NoLegacyModeMapping;
use Lsr\LgDomain\Mode\SettingsSnapshot;
use Lsr\Orm\ModelRepository;
use Lsr\Roadrunner\Tasks\TaskProducer;
use Nette\Caching\Cache as NetteCache;
use Nette\Caching\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Redis;
use ReflectionProperty;
use RuntimeException;
use Spiral\RoadRunner\Jobs\Task\ReceivedTask;
use Spiral\RoadRunner\Metrics\Metrics;
use Tests\Support\LigaStub;
use Tests\Support\Unified\StoredGames;

/**
 * The import with LAC_UNIFIED_GAMES on: it stores the same games as the legacy import followed by `games:migrate`, and
 * no game twice.
 *
 * Needs an installed database made for tests and Redis; run with `composer test:db`. Every test runs in a transaction
 * that is rolled back, with the games the database has deleted in it.
 */
final class UnifiedImportTest extends TestCase
{
    private const string GOLDEN = __DIR__ . '/../Golden/games';
    /** Five players of two teams. */
    private const string TEAM = self::GOLDEN . '/evo5-0504006-0616_archive-3-team-tma.game';
    private const string SURVIVAL = self::GOLDEN . '/evo5-0504013-0954_archive-3-solo-survival.game';
    private const string TEAM_EVO6 = 'evo6-0602022-0009-new-team-play.game';
    /** The services that hold the switch, made again when it is turned. */
    private const array SWITCHED = [
        UnifiedGamesSwitch::class,
        ImportResultFileCommandHandler::class,
        ResultFileImporter::class,
        ResultFileImportFinalizer::class,
        ResultFileRewriteCheck::class,
        ImportService::class,
        CommandBus::class,
        ResultPrintService::class,
        GameHighlightsTask::class,
    ];

    private string $dir;
    private object $precache;

    protected function setUp(): void {
        $dir = sys_get_temp_dir() . '/lac-unified-import-' . uniqid('', true);
        mkdir($dir);
        $this->dir = (string) realpath($dir);
        DB::getConnection()->begin();
        $this->deleteGames();
        DB::delete(ResultFileImportStateRepository::TABLE, ['1 = 1']);
        // Stored regression models, so that the skill of both ways comes from the same ones whatever games are stored
        foreach (['', ...DB::select('game_modes', 'id_mode')->fetchPairs(cache: false)] as $mode) {
            Info::set('hitModelTEAM' . $mode, [4.0, 2.0, 2.5, 3.0]);
            Info::set('hitModelSOLO' . $mode, [5.0, 2.0, 3.5]);
            Info::set('deathModelTEAM' . $mode, [6.0, -0.5, 2.5, 3.0]);
            Info::set('deathModelSOLO' . $mode, [3.0, 3.0, 3.5]);
            Info::set('hitsOwnModel' . $mode, [0.5, 0.75, 0.0, 0.1]);
            Info::set('deathsOwnModel' . $mode, [0.5, 0.75, 0.0, 0.1]);
        }

        $this->unified(true);
        // There is no RoadRunner job queue in a test run: precache through the Redis list the cron mode uses.
        $container = App::getContainer();
        $redis = App::getServiceByType(Redis::class);
        $printService = App::getServiceByType(ResultPrintService::class);
        $taskProducer = App::getServiceByType(TaskProducer::class);
        self::assertInstanceOf(Redis::class, $redis);
        self::assertInstanceOf(ResultPrintService::class, $printService);
        self::assertInstanceOf(TaskProducer::class, $taskProducer);
        $this->precache = App::getService('resultPrecache');
        $container->removeService('resultPrecache');
        $container->addService('resultPrecache', new ResultsPrecacheService($redis, $printService, $taskProducer, 'cron'));
    }

    protected function tearDown(): void {
        Game::clearStaticCache();
        $container = App::getContainer();
        $container->removeService('resultPrecache');
        $container->addService('resultPrecache', $this->precache);
        $this->forgetSwitched();
        self::assertSame(1, (int) DB::query('SELECT @@in_transaction')->fetchSingle(), 'An import committed the test');
        DB::getConnection()->rollback();
        self::clearCaches();
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    #[Test]
    public function every_golden_result_file_is_stored_as_the_legacy_import_and_the_migration_store_it(): void {
        $files = glob(self::GOLDEN . '/*.game') ?: [];

        $this->unified(false);
        $legacy = $this->importAll($files);
        $this->migrate();
        $expected = StoredGames::all();
        $this->deleteGames();
        DB::delete(ResultFileImportStateRepository::TABLE, ['1 = 1']);

        $this->unified(true);
        $unified = $this->importAll($files);
        $actual = StoredGames::all();

        self::assertSame($legacy, $unified, 'Every file ends the same way');
        self::assertGreaterThan(50, count($actual));
        self::assertSame([], StoredGames::differences(self::approved($expected, $actual), $actual));
    }

    #[Test]
    public function a_game_loaded_with_music_a_table_and_a_new_group_is_stored_as_the_legacy_import_stores_it(): void {
        DB::insert('music', ['name' => 'Unified', 'file_name' => 'unified.mp3']);
        $music = DB::getInsertId();
        DB::insert('tables', ['name' => 'Unified', 'grid_col' => 1, 'grid_row' => 1]);
        $table = DB::getInsertId();
        $file = $this->file($this->loaded(['music' => $music, 'table' => $table, 'p2n' => 'Žluťoučký kůň']));

        // The legacy import first, rolled back before the unified one: both start from the same database.
        DB::getConnection()->begin('before_legacy');
        $this->unified(false);
        $this->import($file);
        $this->migrate();
        $expected = StoredGames::all();
        DB::getConnection()->rollback('before_legacy');
        self::clearCaches();

        $this->unified(true);
        $this->import($file);
        $actual = StoredGames::all();

        self::assertSame([], StoredGames::differences(self::approved($expected, $actual), $actual));
        $game = array_values($actual)[0];
        self::assertSame([$music, $table], [$game['music_id'], $game['table']]);
        self::assertSame('Žluťoučký kůň', $game['players'][2]['name']);
        self::assertNotNull($game['group_id']);
    }

    #[Test]
    public function a_tournament_match_gets_the_result_of_its_game(): void {
        DB::insert('tournaments', ['name' => 'Unified', 'format' => 'TEAM', 'start' => new DateTimeImmutable()]);
        $tournament = DB::getInsertId();
        DB::insert('tournament_games', ['id_tournament' => $tournament, 'start' => new DateTimeImmutable()]);
        $match = DB::getInsertId();
        $teams = $gameTeams = [];
        foreach ([1, 2] as $color) {
            DB::insert('tournament_teams', ['id_tournament' => $tournament, 'name' => 'Team ' . $color, 'points' => 0]);
            $teams[$color] = DB::getInsertId();
            DB::insert('tournament_game_teams', ['id_game' => $match, 'key' => $color, 'id_team' => $teams[$color]]);
            $gameTeams[$color] = DB::getInsertId();
        }
        DB::insert('tournament_players', ['id_tournament' => $tournament, 'id_team' => $teams[1], 'nickname' => 'One']);
        $player = DB::getInsertId();

        $results = static fn (): array => [
            array_map(
                static fn ($row): array => [(int) $row->id_team, $row->score, $row->position, $row->points],
                DB::select('tournament_game_teams', '[id_team], [score], [position], [points]')->where('[id_game] = %i', $match)->orderBy('id_team')->fetchAll(cache: false),
            ),
            array_values(DB::select('tournament_teams', '[points]')->where('[id_tournament] = %i', $tournament)->orderBy('id_team')->fetchPairs(cache: false)),
        ];
        $file = $this->file($this->loaded([
            'tournament'      => $tournament,
            'tournament_game' => $match,
            't1tournament'    => $gameTeams[1],
            't2tournament'    => $gameTeams[2],
            'p2tournament'    => $player,
        ]));

        // Only the tournament's own tables are compared: the legacy save of this match loses its second team.
        DB::getConnection()->begin('before_legacy');
        $this->unified(false);
        $this->import($file);
        $legacy = $results();
        DB::getConnection()->rollback('before_legacy');
        self::clearCaches();
        $this->unified(true);
        $this->import($file);

        self::assertSame($legacy, $results());
        self::assertSame([850, 12700], array_column($legacy[0], 1));
        $game = array_values(StoredGames::all())[0];
        self::assertSame($match, $game['match']);
        self::assertSame(
            [1 => $teams[1], 2 => $teams[2]],
            [1 => $game['teams']['1']['tournament_team_id'], 2 => $game['teams']['2']['tournament_team_id']],
        );
        self::assertSame($player, $game['players'][2]['tournament_player_id']);
    }

    #[Test]
    public function a_polled_gate_follows_the_games_as_they_are_written_again(): void {
        $restore = $this->withCache();
        try {
            $complete = (string) file_get_contents(self::TEAM);
            // The console first knows nothing of the pack of vest 3
            $fewer = (string) preg_replace('/^(PACK[XYZ]?|HITS)\{3,[^\r\n]*\R/m', '', $complete);
            $fewer = (string) preg_replace('/^(HITS\{\d+,\d+),\d+,/m', '$1,', $fewer);
            $written = time() - 60;

            $this->import($this->file($fewer, $written));
            $first = $this->poll();
            self::assertCount(4, $first['shown']);
            self::assertEqualsCanonicalizing($first['shown'], $first['best']);
            self::assertSame($first, $this->poll());

            $this->import($this->file($complete, $written), force: true);
            $again = $this->poll();
            self::assertCount(5, $again['shown']);
            self::assertEqualsCanonicalizing($again['shown'], $again['best']);

            // A write that cleans only what every writer of games cleans, as `games:migrate --delta` does
            DB::update('game_players', ['name' => 'Renamed'], ['[vest] = %i', 3]);
            App::getService('cache')->clean([NetteCache::Tags => GameIndex::CACHE_TAGS]);
            $renamed = $this->poll();
            self::assertContains('Renamed', $renamed['shown']);
            self::assertContains('Renamed', $renamed['best']);

            // A write that cleans nothing: the gate is behind, and leaves out a player its cached game does not have
            $player = DB::select('game_players', '*')->where('[vest] = %i', 3)->fetch(cache: false)?->toArray() ?? [];
            unset($player['id']);
            DB::insert('game_players', ['vest' => 9, 'name' => 'Latecomer', 'score' => 99999] + $player);
            self::assertEquals($renamed, $this->poll());
        } finally {
            $restore();
        }
    }

    /**
     * What the gate shows of the last game and of the best players, as a poll of it asks.
     *
     * @return array{shown:list<string>,best:list<string>} Their names, sorted
     */
    private function poll(): array {
        $reader = App::getServiceByType(GameReader::class);
        $index = App::getServiceByType(GameIndex::class);
        $views = App::getServiceByType(GameViews::class);
        $statistics = App::getServiceByType(GameStatistics::class);
        $cache = App::getService('cache');
        self::assertNotNull($reader);
        self::assertNotNull($index);
        self::assertNotNull($views);
        self::assertNotNull($statistics);
        self::assertInstanceOf(Cache::class, $cache);
        $game = new GateGames($reader, $index, $views, $cache)->lastFinished([]);
        self::assertNotNull($game);
        $best = new StandingPlayers($reader, $views, $cache)->of($statistics->top(new GameFilter(), PlayerValue::Score, 10));
        $names = static function (array $players): array {
            $names = array_values(array_map(static fn (PlayerView $player): string => $player->name, $players));
            sort($names);

            return $names;
        };

        return ['shown' => $names($game->players->getAll()), 'best' => $names($best)];
    }

    /**
     * Gives the application its cache, which the tests run without (tests/bootstrap.php), until the returned call.
     *
     * @return Closure(): void
     */
    private function withCache(): Closure {
        $container = App::getContainer();
        $without = $container->getService('cache');
        $storage = $container->getService('cache.storage');
        self::assertInstanceOf(Storage::class, $storage);
        $use = function (object $cache) use ($container): void {
            $container->removeService('cache');
            $container->addService('cache', $cache);
            // What holds the cache it was made with
            foreach ($container->findByType(UnifiedImport::class) as $name) {
                $container->removeService($name);
            }
            $this->unified(true);
        };
        $use(new Cache($storage, null, false));

        return static fn () => $use($without);
    }

    #[Test]
    public function a_file_written_again_updates_its_game_and_keeps_the_mode_and_group_the_staff_set(): void {
        // One time of writing: a second passing between the writes would change the stored file time
        $written = time() - 60;
        $file = $this->file((string) file_get_contents(self::TEAM), $written);
        $this->import($file);
        $first = $this->stored();
        $all = StoredGames::all();
        $imported = array_values($all)[0];
        self::assertSame('TEAM', $imported['game_type']);

        $this->import($this->file((string) file_get_contents(self::TEAM) . "\n", $written));
        self::assertEquals($first, $this->stored());
        self::assertSame($all, StoredGames::all());

        // What a change to a solo mode leaves: its number, title and type, everybody in one team; and another group
        $solo = (int) DB::select('game_modes', 'id_mode')->where('name = %s', 'Deathmatch')->where('type = %s', 'SOLO')->fetchSingle(false);
        DB::insert('game_groups', ['name' => 'Picked by hand', 'active' => 1]);
        $group = DB::getInsertId();
        $team = (int) DB::select('game_teams', 'MIN([id])')->where('game_id = %i', $first['id'])->fetchSingle(false);
        DB::update('games', ['game_type' => 'SOLO', 'mode_name' => 'Deathmatch', 'mode_code' => 'dm', 'group_id' => $group], ['id = %i', $first['id']]);
        DB::update('game_players', ['team_id' => $team], ['game_id = %i', $first['id']]);
        App::getServiceByType(DibiModeNumbers::class)?->store([(int) $first['id'] => $solo]);
        self::clearCaches();

        $this->import($this->file((string) file_get_contents(self::TEAM) . "\n\n", $written));

        self::assertEquals($first, $this->stored());
        $again = array_values(StoredGames::all())[0];
        self::assertSame(
            ['SOLO', 'Deathmatch', 'dm', $solo, 'Picked by hand'],
            [$again['game_type'], $again['mode_name'], $again['mode_code'], $again['mode_number'], $again['group_id']],
        );
        self::assertCount(1, array_unique(array_column($again['players'], 'team')));
        // The results are the ones of the file
        self::assertSame(array_column($imported['players'], 'score'), array_column($again['players'], 'score'));
        self::assertSame(array_column($imported['players'], 'hitsOn'), array_column($again['players'], 'hitsOn'));

        DB::update('games', ['group_id' => null], ['id = %i', $first['id']]);
        self::clearCaches();
        $this->import($this->file((string) file_get_contents(self::TEAM) . "\n\n\n", $written));
        self::assertNull(array_values(StoredGames::all())[0]['group_id']);
    }

    #[Test]
    public function the_file_of_a_stored_game_is_read_again_by_its_code(): void {
        $written = time() - 60;
        $this->import($this->file((string) file_get_contents(self::TEAM), $written));
        $code = $this->stored()['code'];
        $all = StoredGames::all();
        $service = App::getContainer()->getByType(ImportService::class);
        $game = $service->findGame($code);
        self::assertNotNull($game);
        $this->file((string) file_get_contents(self::TEAM) . "\n", $written);

        $response = $service->importGame($game, $this->dir);

        self::assertInstanceOf(SuccessResponse::class, $response);
        self::assertSame($code, $this->stored()['code']);
        self::assertSame($all, StoredGames::all());
    }

    #[Test]
    public function a_new_group_is_created_once_for_a_game(): void {
        $content = $this->loaded(['group' => 'new']);
        $before = (int) DB::select('game_groups', 'COUNT(*)')->fetchSingle(false);

        foreach (['', "\n", "\n\n"] as $rewrite) {
            $this->import($this->file($content . $rewrite));
        }

        self::assertSame($before + 1, (int) DB::select('game_groups', 'COUNT(*)')->fetchSingle(false));
        self::assertStringStartsWith('Skupina ', (string) array_values(StoredGames::all())[0]['group_id']);
    }

    #[Test]
    public function an_empty_or_unfinished_file_becomes_the_game_once_it_is_finished(): void {
        $finished = (string) file_get_contents(self::TEAM);
        // Loaded and playing: the console has not written the end of the game
        $playing = (string) preg_replace('/^(TIMING\{[^,]+,[^,]+,[^,]+,\s*\d+),\d+,\d+\}/m', '$1,20000101000000,20000101000000}', $finished);
        $empty = (string) preg_replace('/^(PACKX\{\d+),[^,]*,[^,]*,/m', '$1,0,0,', $finished);
        self::assertNotSame($finished, $playing);
        self::assertNotSame($finished, $empty);

        $this->import($this->file($playing), ResultFileImportStatus::LOADED);
        self::assertSame([], StoredGames::all());
        $this->import($this->file($empty), ResultFileImportStatus::SKIPPED);
        self::assertSame([], StoredGames::all());
        $this->import($this->file($finished));

        self::assertSame([-400, 1100, 4950, 150, 7750], array_column(array_values(StoredGames::all())[0]['players'], 'score'));
    }

    #[Test]
    public function a_rewrite_that_lost_a_pack_is_kept_out_and_a_forced_one_loses_what_it_loses_today(): void {
        $complete = (string) file_get_contents(self::TEAM);
        // The pack of vest 3 sent nothing: its PACK row stays, its results and its row and column of the hits are gone
        $lost = (string) preg_replace('/^(PACKX|PACKY|HITS)\{3,[^\r\n]*\R/m', '', $complete);
        $lost = (string) preg_replace('/^(HITS\{\d+,\d+),\d+,/m', '$1,', $lost);
        // And then the console forgets the pack altogether
        $gone = (string) preg_replace('/^PACKZ?\{3,[^\r\n]*\R/m', '', $lost);
        $sequence = [[$complete, false], [$lost, false], [$lost . "\n", true], [$lost . "\n\n", false], [$gone, true]];

        // Both runs write their own files: with one time of writing for their `file_time` to agree
        $written = time() - 60;

        $run = function () use ($sequence, $written): array {
            $steps = [];
            foreach ($sequence as [$content, $force]) {
                $event = $this->import($this->file($content, $written), force: $force);
                $this->migrate();
                $steps[] = [$event, StoredGames::all()];
            }

            return $steps;
        };

        DB::getConnection()->begin('before_legacy');
        $this->unified(false);
        $legacy = $run();
        DB::getConnection()->rollback('before_legacy');
        self::clearCaches();
        $this->unified(true);
        $unified = [];
        foreach ($sequence as [$content, $force]) {
            $event = $this->import($this->file($content, $written), force: $force);
            $unified[] = [$event, StoredGames::all()];
        }

        self::assertSame(['imported', 'players-missing', 'imported', 'imported', 'imported'], array_column($unified, 0));
        foreach ($unified as $step => [$event, $games]) {
            self::assertSame($legacy[$step][0], $event);
            self::assertSame([], StoredGames::differences(self::approved($legacy[$step][1], $games), $games), 'Step ' . $step);
        }
        $player = array_values($unified[4][1])[0]['players'][3];
        self::assertSame(0, $player['score']);
    }

    #[Test]
    public function an_import_gives_up_without_writing_while_another_one_holds_the_games(): void {
        $file = $this->file((string) file_get_contents(self::TEAM));
        // Another worker, on its own connection, is storing a game
        $other = new Connection(DB::getConnection()->connection->getConfig());
        $lock = 'CONCAT(DATABASE(), %s)';
        self::assertSame(1, (int) $other->query('SELECT GET_LOCK(' . $lock . ', 0)', ':unified-game-import')->fetchSingle());
        try {
            $container = App::getContainer();
            $import = $container->createInstance(UnifiedImport::class, [
                'logger'          => App::getService('domainImport.logger'),
                'mappingFile'     => '',
                'lockWaitSeconds' => 1,
            ]);
            $importer = $container->createInstance(ResultFileImporter::class, ['unifiedImport' => $import]);

            $this->import($file, ResultFileImportStatus::FAILED, importer: $importer);
            self::assertSame([], StoredGames::all());

            // A worker that dies frees the games with its connection
            $other->disconnect();
            $this->import($this->file((string) file_get_contents(self::TEAM) . "\n"), importer: $importer);
            self::assertCount(1, StoredGames::all());
        } finally {
            $other->disconnect();
        }
    }

    #[Test]
    public function a_file_that_gives_another_start_finds_its_game(): void {
        $content = (string) file_get_contents(self::TEAM);
        $at = static fn (int $seconds): string => (string) preg_replace_callback(
            '/^(TIMING\{(\d+),[^,]+,[^,]+,\s*)(\d+)/m',
            static fn (array $match): string => $match[1] . date('YmdHis', (int) strtotime($match[3]) + $seconds * (int) $match[2]),
            $content,
        );
        self::assertNotSame($content, $at(1));
        // Stored with the start of play, the file then gives the time the start was pressed, `timing.before` earlier
        $this->import($this->file($content));
        $first = $this->stored();
        $this->import($this->file($at(-1)));
        self::assertEquals($first, $this->stored());

        // Read again for the game, a file whose start the lookup by start cannot know is still that game
        $service = App::getContainer()->getByType(ImportService::class);
        $game = $service->findGame($first['code']);
        self::assertNotNull($game);
        $this->file($at(-200));
        self::assertInstanceOf(SuccessResponse::class, $service->importGame($game, $this->dir));
        self::assertEquals($first, $this->stored());
    }

    /**
     * Changes of mode the staff can make by hand; a solo game cannot be made a team one.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function handModes(): iterable {
        foreach (['EVO-5' => '/evo5-0504011-0031_archive-1-team-deathmachbm.game', 'EVO-6' => '/' . self::TEAM_EVO6] as $system => $fixture) {
            yield $system . ' team to another team mode' => [self::GOLDEN . $fixture, 'Survival', 'TEAM'];
            yield $system . ' team to solo' => [self::GOLDEN . $fixture, 'Deathmatch', 'SOLO'];
        }
    }

    #[Test]
    #[DataProvider('handModes')]
    public function a_file_written_again_gives_the_game_the_staff_changed_the_mode_of(string $fixture, string $mode, string $type): void {
        $content = (string) file_get_contents($fixture);
        $system = str_contains($content, 'EVO-6 MAXX') ? 'evo6' : 'evo5';
        $file = $this->dir . '/' . ($system === 'evo6' ? 'evo6-0001.game' : '0001.game');
        $written = time() - 60;
        file_put_contents($file, $content);
        touch($file, $written);

        // A mode is offered to the systems the arena has
        if ($system === 'evo6') {
            DB::insert('systems', ['name' => 'Evo6', 'type' => 'evo6', 'system_ip' => '', 'results_dir' => '', 'game_load_dir' => '', 'music_dir' => '']);
            self::clearCaches();
        }

        // The reference: the game changed by hand once, as the application does it, and migrated
        $this->unified(false);
        $this->import($file);
        $modeId = (int) DB::select('game_modes', 'id_mode')->where('name = %s', $mode)->where('type = %s', $type)->fetchSingle(false);
        $this->changeModeByHand((string) DB::select($system . '_games', 'code')->fetchSingle(false), $modeId);
        $this->migrate();
        $expected = StoredGames::all();
        $first = array_values($expected)[0];
        self::assertSame([$type, $modeId], [$first['game_type'], $first['mode_number']]);

        // The console writes the file again
        $this->unified(true);
        file_put_contents($file, $content . "\n");
        touch($file, $written);
        $this->import($file);
        $actual = StoredGames::all();

        $expected = self::approved($expected, $actual);
        // The places follow the new scores. After a change by hand they follow the old ones: a known fault of that edit.
        $key = array_key_first($actual);
        foreach (['players', 'teams'] as $of) {
            $scores = array_column($actual[$key][$of], 'score', 'position');
            ksort($scores);
            self::assertSame(range(1, count($actual[$key][$of])), array_keys($scores), 'Every place once');
            $best = array_values($scores);
            rsort($best);
            self::assertSame($best, array_values($scores), 'The places of the ' . $of . ' follow their scores');
            foreach ($actual[$key][$of] as $id => $row) {
                $expected[$key][$of][$id]['position'] = $row['position'];
            }
        }
        // The winner, the team scores with their bonus, the skill and everything else are the ones of the change by hand
        self::assertSame([], StoredGames::differences($expected, $actual));
    }

    private function changeModeByHand(string $code, int $modeId): void {
        $bus = App::getServiceByType(CommandBus::class);
        self::assertInstanceOf(CommandBus::class, $bus);
        // The scores and the skills a change queues, at once
        $now = $this->createStub(CommandBus::class);
        $now->method('dispatch')->willReturnCallback($bus->dispatch(...));
        $now->method('dispatchAsync')->willReturnCallback($bus->dispatch(...));
        $game = GameFactory::getByCode($code);
        $mode = GameModeFactory::getById($modeId, ['system' => $game::SYSTEM]);
        self::assertNotNull($mode);

        $response = new AssignGameModeCommandHandler($now)->handle(new AssignGameModeCommand($game, $mode));

        self::assertTrue($response->success, $response->message ?? '');
        self::clearCaches();
    }

    #[Test]
    public function a_table_keeps_its_game_when_the_application_starts_again(): void {
        DB::insert('tables', ['name' => 'Unified', 'grid_col' => 1, 'grid_row' => 1]);
        $table = DB::getInsertId();
        $this->import($this->file($this->loaded(['table' => $table])));

        self::assertTrue(TableGameLinkSync::install());

        self::assertSame($table, array_values(StoredGames::all())[0]['table']);
    }

    #[Test]
    public function a_game_that_cannot_be_stored_whole_leaves_nothing_and_a_stored_one_is_queued_for_laserliga(): void {
        $config = App::getServiceByType(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $property = new ReflectionProperty(Config::class, 'config');
        $values = $property->getValue($config);
        $on = $values;
        $on['ENV']['LIGA_OUTBOX'] = 'true';
        $property->setValue($config, $on);
        DB::delete(OutboxRepository::TABLE, ['1 = 1']);
        $content = $this->loaded(['group' => 'new']);
        $groups = (int) DB::select('game_groups', 'COUNT(*)')->fetchSingle(false);
        $queued = static fn (): array => array_values(DB::select(OutboxRepository::TABLE, '[entity]')->fetchPairs(cache: false));

        try {
            $extensions = new ReflectionProperty(Game::class, 'extensions');
            // Fails after every other extension, the outbox one included, has saved
            $extensions->setValue(null, [...Game::getExtensions(), $this->failingExtension()]);
            $this->import($this->file($content), ResultFileImportStatus::FAILED);

            self::assertSame([], StoredGames::all());
            self::assertSame($groups, (int) DB::select('game_groups', 'COUNT(*)')->fetchSingle(false));
            self::assertSame([], $queued());

            Game::clearStaticCache();
            $this->import($this->file($content . "\n"));
            self::assertSame([$this->stored()['code']], $queued());
        } finally {
            $property->setValue($config, $values);
        }
    }

    #[Test]
    public function the_settings_of_its_load_stay_with_the_game(): void {
        $loadTime = self::start() - 60;
        $snapshot = new SettingsSnapshot('tma-team', System::Evo5, 'default', [], ['lives' => 5], [], true);
        App::getServiceByType(DibiLoadSnapshots::class)?->record('x-' . $loadTime, $snapshot);

        $this->import($this->file($this->loaded([])));

        $game = $this->stored();
        $record = App::getServiceByType(DibiGameSnapshots::class)?->find((int) $game['id']);
        self::assertNotNull($record);
        self::assertFalse($record->manual);
        self::assertTrue($record->rankable);
        self::assertEquals($snapshot, $record->snapshot);
        self::assertSame('lives', $record->differences[0]->key ?? null);
        self::assertSame('tma-team', array_values(StoredGames::all())[0]['mode_code']);

        // A second game of the same load, a minute later
        $second = (string) preg_replace_callback(
            '/^(TIMING\{[^,]+,[^,]+,[^,]+,\s*)(\d+)/m',
            static fn (array $match): string => $match[1] . date('YmdHis', (int) strtotime($match[2]) + 60),
            $this->loaded([]),
        );
        $this->import($this->file($second));

        self::assertSame(
            [['tma-team', false], ['tma-team', false]],
            array_map(
                static fn (array $stored): array => [$stored['mode_code'], $stored['snapshot']['manual']],
                array_values(StoredGames::all()),
            ),
        );
    }

    /**
     * The differences between the two ways that are decided on, taken out of the expected games: the migration records
     * the values it recalculated, only it makes a team game that looks solo a solo one, and it takes no remaining lives
     * of games before their column came in April 2025 (the import reads them from the file).
     *
     * @param array<string,array<string,mixed>> $expected
     * @param array<string,array<string,mixed>> $actual
     *
     * @return array<string,array<string,mixed>>
     */
    private static function approved(array $expected, array $actual): array {
        foreach ($expected as $key => $game) {
            $looksSolo = ($game['meta']['legacy']['gameType'] ?? null) === 'TEAM';
            unset($expected[$key]['meta']['legacy']);
            if (substr($key, strpos($key, ' ') + 1) < '2025-04-01') {
                foreach ($game['players'] as $vest => $player) {
                    if (($player['stats']['lives_rest'] ?? null) === null) {
                        $expected[$key]['players'][$vest]['stats']['lives_rest'] = $actual[$key]['players'][$vest]['stats']['lives_rest'] ?? null;
                    }
                }
            }
            if ($looksSolo && isset($actual[$key])) {
                $expected[$key]['game_type'] = 'TEAM';
                $expected[$key]['mode_code'] = $actual[$key]['mode_code'];
                $expected[$key]['snapshot']['mode'] = $actual[$key]['snapshot']['mode'] ?? null;
            }
        }

        return $expected;
    }

    #[Test]
    public function with_the_outbox_off_an_imported_game_is_sent_at_once_and_marked(): void {
        $stub = LigaStub::start($this->createStub(Metrics::class));
        try {
            // Made again, with the stub's client
            $this->unified(true);
            $this->import($this->file((string) file_get_contents(self::TEAM)));

            $games = array_values(array_filter($stub->requests(), static fn (array $request): bool => $request[1] === '/api/games'));
            self::assertCount(1, $games);
            /** @var array{system:string,games:list<array{players:list<mixed>}>} $body */
            $body = json_decode($games[0][2], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('evo5', $body['system']);
            self::assertCount(5, $body['games'][0]['players']);
            self::assertNotNull(DB::query('SELECT [synced_at] FROM [games]')->fetchSingle());
        } finally {
            $stub->stop();
        }
    }

    /**
     * What LaserLiga gets: right after an import and when the game is sent later from the database, each as the same
     * send of the legacy tables has it. Ids and codes aside, only what the unified import stores differs, the skill and,
     * later, the relative values ({@see SentAtImport} holds what tells the two sends
     * apart).
     */
    #[Test]
    public function every_golden_file_goes_to_liga_as_it_does_today_both_at_once_and_later(): void {
        $files = glob(self::GOLDEN . '/*.game') ?: [];
        $compared = 0;
        $refused = [];
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            foreach ($files as $source) {
                $old = $this->sendBothWays($source, false);
                $new = $this->sendBothWays($source, true);
                $name = basename($source, '.game');
                if ($old === null) {
                    if ($new !== null) {
                        $refused[] = $name;
                    }
                    continue;
                }
                self::assertNotNull($new, $name);
                self::assertSame(
                    self::withStored($old['at'], $new['stored'], relative: false),
                    $new['at'],
                    $name . ' right after the import',
                );
                self::assertSame(
                    self::withStored($old['later'], $new['stored'], relative: true),
                    $new['later'],
                    $name . ' sent later',
                );
                $compared++;
            }
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $refused, 'sent by the unified import only');
        // The rest of the 82 files neither import takes
        self::assertSame(70, $compared);
    }

    /**
     * Imports the file with the switch off or on and sends the game the two ways, from the same database each time.
     *
     * @return array{at:string,later:string,stored:array<int,array{skill:int,hits:?float,deaths:?float}>}|null
     *         The two requests as JSON with names for ids, null when the import sent nothing
     */
    private function sendBothWays(string $source, bool $unified): ?array {
        DB::getConnection()->begin('both_ways');
        $stub = LigaStub::start($this->createStub(Metrics::class));
        try {
            $this->unified($unified);
            $file = $this->dir . '/' . basename($source);
            copy($source, $file);
            touch($file, 1_700_000_000);
            $result = $this->handle($file, true, null);
            unlink($file);
            $at = self::gamesRequest($stub);
            if ($at === null || $result->gameCode === null) {
                return null;
            }
            $code = $result->gameCode;
            $stored = [];
            self::clearCaches();
            // Unsent again, as a game whose send at the import failed
            if ($unified) {
                DB::query('UPDATE [games] SET [synced_at] = NULL WHERE [code] = %s', $code);
                $game = App::getServiceByType(GameReader::class)?->byCode($code)?->game;
                self::assertNotNull($game);
                foreach ($game->players() as $player) {
                    $stats = $player->stats;
                    self::assertInstanceOf(LaserMaxxPlayerStats::class, $stats);
                    $stored[$player->vest] = ['skill' => $player->skill, 'hits' => $stats->relativeHits, 'deaths' => $stats->relativeDeaths];
                }
                self::assertTrue(App::getServiceByType(StoredGameSender::class)?->send([$code]), basename($source));
            } else {
                $game = GameFactory::getByCode($code);
                self::assertNotNull($game);
                $game->sync = false;
                self::assertTrue($stub->api->syncGames($game::SYSTEM, [$game]), basename($source));
            }
            $later = self::gamesRequest($stub);
            self::assertNotNull($later);

            return ['at' => self::named($at, $code), 'later' => self::named($later, $code), 'stored' => $stored];
        } finally {
            $stub->stop();
            DB::getConnection()->rollback('both_ways');
            self::clearCaches();
        }
    }

    private static function gamesRequest(LigaStub $stub): ?string {
        foreach ($stub->requests() as [$method, $path, $body]) {
            if ($method === 'POST' && $path === '/api/games') {
                return $body;
            }
        }

        return null;
    }

    /** The request with the game's code and the ids the database gave replaced by what they stand for. */
    private static function named(string $body, string $code): string {
        /** @var array{system:string,games:list<array<string,mixed>>} $data */
        $data = json_decode(str_replace($code, '<code>', $body), true, flags: JSON_THROW_ON_ERROR);
        foreach ($data['games'] as &$game) {
            $game['id'] = '<game>';
            foreach (['group', 'music', 'table'] as $relation) {
                if (isset($game[$relation]['id'])) {
                    $game[$relation]['id'] = '<' . $relation . '>';
                }
            }
            foreach ($game['teams'] as &$team) {
                $team['id'] = '<team ' . $team['color'] . '>';
            }
            unset($team);
            foreach ($game['players'] as &$player) {
                $player = self::namedPlayer($player);
            }
            unset($player);
        }
        unset($game);

        return json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string,mixed> $player
     *
     * @return array<string,mixed>
     */
    private static function namedPlayer(array $player): array {
        $player['id'] = '<player ' . $player['vest'] . '>';
        if (isset($player['team'])) {
            $player['team']['id'] = '<team ' . $player['team']['color'] . '>';
        }
        foreach ($player['hitPlayers'] as $vest => $hit) {
            $player['hitPlayers'][$vest]['shot'] = '<player ' . $hit['shotVest'] . '>';
            $player['hitPlayers'][$vest]['target'] = '<player ' . $hit['targetVest'] . '>';
        }
        foreach ($player['players'] ?? [] as $index => $linked) {
            $player['players'][$index] = self::namedPlayer($linked);
        }

        return $player;
    }

    /**
     * The legacy request with the values the unified import stores otherwise.
     *
     * @param array<int,array{skill:int,hits:?float,deaths:?float}> $stored By vest
     * @param bool $relative Whether the relative values are the stored ones too: sent later, they come from the database
     */
    private static function withStored(string $body, array $stored, bool $relative): string {
        /** @var array{system:string,games:list<array{players:array<int,array<string,mixed>>}>} $data */
        $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        foreach ($data['games'] as &$game) {
            foreach ($game['players'] as &$player) {
                $values = $stored[$player['vest']];
                $player['skill'] = $player['avgSkill'] = $values['skill'];
                if ($relative) {
                    $player['relativeHits'] = $values['hits'];
                    $player['relativeDeaths'] = $values['deaths'];
                }
            }
            unset($player);
        }
        unset($game);

        return json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    #[Test]
    public function the_print_of_an_imported_game_is_made_from_the_unified_tables_and_dropped_when_it_is_written_again(): void {
        $redis = App::getServiceByType(Redis::class);
        self::assertInstanceOf(Redis::class, $redis);
        $redis->del(ResultsPrecacheService::KEY);
        $this->import($this->file((string) file_get_contents(self::TEAM)));
        $code = (string) DB::query('SELECT [code] FROM [games]')->fetchSingle();

        // What the precache job does with the code the import queued
        self::assertSame([$code], $redis->lRange(ResultsPrecacheService::KEY, 0, -1));
        $print = App::getServiceByType(ResultPrintService::class);
        self::assertNotNull($print);
        self::assertNotNull($print->findGame($code));

        $cached = $print->getHtmlFilePath($print->findGame($code), PrintStyle::getActiveStyleId(), 'default');
        file_put_contents($cached, 'the print before');
        $this->import($this->file((string) file_get_contents(self::TEAM) . "\n"));

        self::assertFileDoesNotExist($cached);
    }

    /** A game in a mode with its own template too: its stylesheet goes to the PDF service with the template's */
    public static function printedGames(): array {
        return [
            'team game, default template'     => [self::TEAM, 'default', 'default.css'],
            'survival game, graphical template' => [self::SURVIVAL, 'graphical', 'graphical_survival.css'],
        ];
    }

    #[Test]
    #[DataProvider('printedGames')]
    public function the_precache_job_prints_an_imported_game_to_a_pdf(string $file, string $template, string $stylesheet): void {
        $gotenberg = new class ('http://gotenberg.invalid', 3000) extends GotenbergService {
            /** @var list<array<string,string>> The files of each request, by their names */
            public array $requests = [];

            public function post(string $path, array $formData = [], array $headers = []): ResponseInterface {
                $files = [];
                foreach ($formData as $part) {
                    if (is_resource($part['contents'])) {
                        $files[basename(stream_get_meta_data($part['contents'])['uri'])] = (string) stream_get_contents($part['contents']);
                    }
                }
                $this->requests[] = $files;
                return new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-printed');
            }
        };
        $container = App::getContainer();
        $name = $container->findByType(GotenbergService::class)[0];
        $real = $container->getService($name);
        $container->removeService($name);
        $container->addService($name, $gotenberg);
        $code = null;
        try {
            $this->unified(true);
            $this->import($this->file((string) file_get_contents($file)));
            $code = (string) DB::query('SELECT [code] FROM [games]')->fetchSingle();
            // A new installation has no background images
            DB::update('print_styles', ['bg' => 'assets/favicon/favicon-32x32.png', 'bg_landscape' => 'assets/favicon/favicon-32x32.png'], ['1 = 1']);
            Info::set('default_print_template', $template);
            // The print's QR code needs it, and another test may have left it unset; reset with the transaction
            Info::set('liga_api_url', 'http://liga.invalid/');
            self::clearCaches();
            $print = App::getServiceByType(ResultPrintService::class);
            $redis = App::getServiceByType(Redis::class);
            $taskProducer = App::getServiceByType(TaskProducer::class);
            self::assertInstanceOf(ResultPrintService::class, $print);
            self::assertInstanceOf(Redis::class, $redis);
            self::assertInstanceOf(TaskProducer::class, $taskProducer);
            $style = PrintStyle::getActiveStyleId();
            // The PDF printed from the legacy tables, before the switch was turned on
            $before = $print->getTmpDir() . $code . '-' . $template . '-' . $style . 'x1.' . App::getShortLanguageCode() . '.pdf';
            file_put_contents($before, 'printed before the switch');

            // Today's fault, the same with the legacy tables: the HTML of a mode's own template is cached into a
            // directory that does not exist
            $warnings = [];
            set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
                $warnings[] = strstr($message, '(', true);
                return true;
            }, E_WARNING);
            try {
                self::assertTrue(new ResultsPrecacheService($redis, $print, $taskProducer, 'cron')->precacheGameByCode($code));
            } finally {
                restore_error_handler();
            }
            self::assertSame($stylesheet === 'default.css' ? [] : ['file_put_contents'], $warnings);

            self::assertCount(1, $gotenberg->requests);
            $parts = $gotenberg->requests[0];
            self::assertArrayHasKey($stylesheet, $parts);
            $player = (string) DB::query('SELECT [name] FROM [game_players] ORDER BY [score] DESC LIMIT 1')->fetchSingle();
            self::assertStringContainsString(htmlspecialchars($player), $parts['index.html']);

            $game = $print->findGame($code);
            self::assertNotNull($game);
            $pdf = $print->getResultsPdf($game, $style, $template);
            self::assertNotSame($before, $pdf);
            self::assertStringEqualsFile($pdf, '%PDF-printed');
            self::assertCount(1, $gotenberg->requests, 'The precached file is served');
        } finally {
            $container->removeService($name);
            $container->addService($name, $real);
            foreach ($code === null ? [] : (glob(TMP_DIR . 'results/' . $code . '*') ?: []) as $printed) {
                unlink($printed);
            }
        }
    }

    #[Test]
    public function the_highlights_job_of_an_imported_game_reads_it_from_the_unified_tables(): void {
        $this->import($this->file((string) file_get_contents(self::TEAM)));
        $code = (string) DB::query('SELECT [code] FROM [games]')->fetchSingle();
        $job = App::getServiceByType(GameHighlightsTask::class);
        self::assertNotNull($job);
        $task = $this->createMock(ReceivedTask::class);
        $task->expects($this->once())->method('ack');
        $task->expects($this->never())->method('nack');

        ob_start();
        try {
            $job->process($task, new GameHighlightsPayload($code));
        } finally {
            ob_end_clean();
        }

        self::assertGreaterThan(0, (int) DB::query('SELECT COUNT(*) FROM [game_highlights] WHERE [code] = %s', $code)->fetchSingle());
    }

    private function migrate(): void {
        $migration = App::getServiceByType(GameMigration::class);
        self::assertNotNull($migration);
        $options = new GameMigrationOptions(new NoLegacyModeMapping(), write: true);
        foreach ([System::Evo5, System::Evo6] as $system) {
            $source = $migration->source($system);
            $result = $migration->refresh($source, $options, $migration->legacyGames($system));
            self::assertSame([], $result->report->anomalies);
        }
        self::clearCaches();
    }

    private function unified(bool $on): void {
        $this->forgetSwitched();
        App::getContainer()->addService('game.unifiedSwitch', new UnifiedGamesSwitch($on));
        self::clearCaches();
    }

    private function forgetSwitched(): void {
        $container = App::getContainer();
        foreach (self::SWITCHED as $type) {
            foreach ($container->findByType($type) as $name) {
                $container->removeService($name);
            }
        }
    }

    private function deleteGames(): void {
        DB::query('DELETE FROM [games]');
        DB::query('DELETE FROM [game_legacy_ids]');
        foreach (['evo5', 'evo6'] as $system) {
            foreach (['hits', 'players', 'teams', 'games'] as $table) {
                DB::query('DELETE FROM %n', $system . '_' . $table);
            }
        }
        DB::query('DELETE FROM [table_games]');
        DB::query('UPDATE [tournament_games] SET [code] = NULL');
        self::clearCaches();
    }

    private static function clearCaches(): void {
        $cache = App::getService('cache');
        assert($cache instanceof Cache);
        $cache->clean([NetteCache::All => true]);
        ModelRepository::clearInstances();
        // Holds the regression coefficients a test writes
        Info::clearStaticCache();
    }

    /**
     * @param list<string> $files
     *
     * @return array<string,string> How each ended
     */
    private function importAll(array $files): array {
        $ended = [];
        // The parser warns about the short lines of some old files, the same way on both paths.
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            foreach ($files as $file) {
                $result = $this->handle($file, false, null);
                $ended[basename($file)] = $result->status->value . ' ' . $result->event;
            }
        } finally {
            restore_error_handler();
        }

        return $ended;
    }

    private function file(string $content, ?int $written = null): string {
        $file = $this->dir . '/0001.game';
        file_put_contents($file, $content);
        if ($written !== null) {
            touch($file, $written);
        }

        return $file;
    }

    /** @return string The event of the import */
    private function import(
        string                 $file,
        ResultFileImportStatus $expected = ResultFileImportStatus::IMPORTED,
        bool                   $force = false,
        ?ResultFileImporter    $importer = null,
    ): string {
        $result = $this->handle($file, $force, $importer);
        // A forced or a skipped version is told apart by its event
        if ($result->event !== 'players-missing') {
            self::assertSame($expected, $result->status, $result->error ?? (string) $result->event);
        }

        return (string) $result->event;
    }

    private function saveSeen(string $file): void {
        App::getServiceByType(ResultFileImportStateRepository::class)?->saveSeen(
            new ResultFileVersionFactory()->fromFile($file),
            str_contains(basename($file), 'evo6') ? 'evo6' : 'evo5',
            ResultFileImportStatus::QUEUED,
            new DateTimeImmutable(),
        );
    }

    private function handle(string $file, bool $force, ?ResultFileImporter $importer): ImportResultFileCommandResult {
        clearstatcache();
        $version = new ResultFileVersionFactory()->fromFile($file);
        $this->saveSeen($file);
        $handler = App::getContainer()->createInstance(
            ImportResultFileCommandHandler::class,
            $importer === null ? [] : ['importer' => $importer],
        );

        return $handler->handle(
            new ImportResultFileCommand(
                path: $version->path,
                pathHash: $version->pathHash,
                system: str_contains(basename($file), 'evo6') ? 'evo6' : 'evo5',
                mtime: $version->mtime,
                size: $version->size,
                contentHash: $version->contentHash,
                version: $version->version,
                force: $force,
            ),
        );
    }

    /**
     * The only stored game.
     *
     * @return array{id:int,code:string}
     */
    private function stored(): array {
        $rows = DB::select('games', '[id], [code]')->fetchAll(cache: false);
        self::assertCount(1, $rows);

        return ['id' => (int) $rows[0]->id, 'code' => (string) $rows[0]->code];
    }

    private static function start(): int {
        preg_match('/^TIMING\{[^,]+,[^,]+,[^,]+,\s*(\d+)/m', (string) file_get_contents(self::TEAM), $match);
        $start = DateTimeImmutable::createFromFormat('YmdHis', $match[1] ?? '');
        self::assertNotFalse($start);

        return $start->getTimestamp();
    }

    /**
     * The result file of a game LAC loaded a minute before it started.
     *
     * @param array<string,int|string> $meta
     */
    private function loaded(array $meta): string {
        $json = json_encode($meta + ['hash' => 'x', 'mode' => '3-TEAM-TMA', 'loadTime' => self::start() - 60], JSON_THROW_ON_ERROR);
        $content = preg_replace(
            '/^GROUP\{[^}#]*\}#/m',
            'GROUP{,' . base64_encode((string) gzdeflate((string) gzdeflate($json))) . '}#',
            (string) file_get_contents(self::TEAM),
            count: $replaced,
        );
        self::assertSame(1, $replaced);

        return (string) $content;
    }

    private function failingExtension(): GameDataExtensionInterface {
        $extension = $this->createStub(GameDataExtensionInterface::class);
        $extension->method('save')->willThrowException(new RuntimeException('It broke at the end of the save.'));

        return $extension;
    }
}
