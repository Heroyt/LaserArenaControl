<?php

declare(strict_types=1);

namespace Tests\Support\HandEdits;

use App\Core\App;
use App\CQRS\AsyncCommandBus;
use App\CQRS\CommandHandlers\AssignGameModeCommandHandler;
use App\CQRS\CommandHandlers\ImportResultFileCommandHandler;
use App\CQRS\CommandHandlers\SetGameGroupCommandHandler;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\GameModes\AbstractMode;
use App\Http\Controllers\Api\GameHelpers;
use App\Http\Controllers\Api\Games;
use App\Http\Controllers\Api\Results;
use App\Models\System;
use App\Models\SystemType;
use App\Packs\PackIntake;
use App\Services\EventService;
use App\Services\ImportService;
use App\Services\LaserLiga\Outbox\OutboxRepository;
use App\Services\Mercure\MercureHub;
use App\Services\ResultFileImportFinalizer;
use App\Services\ResultPrintService;
use App\Tasks\HandleCommandTask;
use App\Tasks\Payloads\HandleCommandPayload;
use Lsr\Core\Config;
use Lsr\CQRS\CommandBus;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use Lsr\Roadrunner\Tasks\Serializers\TaskSerializerInterface;
use Lsr\Roadrunner\Tasks\TaskProducer;
use ReflectionProperty;
use Tests\Support\DisposableDatabase;
use Tests\Support\InProcessClient;
use Tests\Support\Pages\PageGolden;
use Tests\Support\Pages\PageWorld;

/**
 * What staff change on a finished game, done through the application's routes on games imported from golden result
 * files. Every test has its own world.
 *
 * The imported games count as sent to LaserLiga, so a test sees whether an edit marks them unsent. The job queue is
 * replaced: {@see runQueuedTasks()} runs what an edit queued, as the jobs worker does. Events for the browsers are kept
 * instead of published.
 *
 * No route of the application changes the name or the account of a player of a finished game, and a player's team (and
 * with it the colour) changes only when a team game becomes a solo one.
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:integration`.
 */
trait EditsFinishedGames
{
    use DisposableDatabase;

    /** Team deathmatch, 2 teams, 11 players, many team-mate hits */
    private const string TEAM_EVO5 = 'evo5-0504011-0031_archive-1-team-deathmachbm';
    /** Základny, 2 teams, 7 players, powers */
    private const string BASES_EVO5 = 'evo5-0504011-0053_archive-3-team-zakladny';
    /** Solo deathmatch, 9 players */
    private const string SOLO_EVO5 = 'evo5-0504011-0075_archive-2-solo-deathmach';
    /** Solo survival, 9 players, two of them with the survival bonus */
    private const string SURVIVAL_EVO5 = 'evo5-0504014-0022_archive-3-solo-survivalbm';
    /** Team deathmatch, 2 teams, 8 players, in a group */
    private const string TEAM_EVO6 = 'evo6-0602022-fs-0589-01-t-dm-13-bm';
    /** Solo deathmatch, 5 players, in a group */
    private const string SOLO_EVO6 = 'evo6-0602022-fs-0174-02-s-dm-bm';
    /** Team survival, 4 teams, 8 players */
    private const string SURVIVAL_EVO6 = 'evo6-0602022-fs-0115-04-t-survival-bm';
    /** T.M.A, 5 teams, 11 players, in a group */
    private const string TMA_EVO6 = 'evo6-0602022-fs-0309-01-t-tma-13-bm';

    /** The seeded game modes of a new installation, by id */
    private const int TEAM_DEATHMATCH = 1;
    private const int DEATHMATCH = 2;
    private const int TMA = 6;
    /** Barvičky is a solo mode in the seed; an arena may have it as a team mode */
    private const int BARVICKY = 5;
    private const int SURVIVAL = 9;
    private const int TEAM_SURVIVAL = 10;

    private ?PageWorld $world = null;
    private RecordingTaskProducer $tasks;
    private RecordingMercureHub $hub;

    /** @var array<string, object> The services the test replaced, by their names */
    private array $replaced = [];

    /** @var array<array-key, mixed>|null The configuration before the outbox was switched on */
    private ?array $config = null;

    /** @var list<string> */
    private array $printFiles = [];

    /** The EVO-6 system the test added */
    private ?int $system = null;

    /** @var list<int> Game modes the test added */
    private array $modes = [];

    protected function setUp(): void {
        parent::setUp();
        $this->requireDisposableDatabase();
        if (PageWorld::hasGames()) {
            self::markTestSkipped('The hand edit tests need a database without games.');
        }
        $this->tasks = new RecordingTaskProducer(App::getContainer()->getByType(TaskSerializerInterface::class));
        $this->hub = new RecordingMercureHub();
        $this->replace(TaskProducer::class, $this->tasks);
        $this->replace(MercureHub::class, $this->hub);
        $this->forgetUsers();
        $this->addEvo6();
    }

    protected function tearDown(): void {
        $this->tearDownHandEdits();
    }

    /** What a test class with a `tearDown()` of its own calls at its end. */
    private function tearDownHandEdits(): void {
        if ($this->replaced === []) {
            parent::tearDown();
            return;
        }
        foreach ($this->printFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->printFiles = [];
        if ($this->config !== null) {
            $this->configValues()->setValue(App::getServiceByType(Config::class), $this->config);
            $this->config = null;
        }
        DB::delete(OutboxRepository::TABLE, ['1 = 1']);
        $this->world?->destroy();
        $this->world = null;
        if ($this->modes !== []) {
            DB::delete(AbstractMode::TABLE, ['id_mode IN %in', $this->modes]);
            $this->modes = [];
            GameModeFactory::clearStaticCache();
        }
        if ($this->system !== null) {
            DB::delete(System::TABLE, ['id_system = %i', $this->system]);
            $this->system = null;
            ModelRepository::clearInstances();
        }
        $container = App::getContainer();
        foreach ($this->replaced as $name => $service) {
            $container->removeService($name);
            $container->addService($name, $service);
        }
        $this->replaced = [];
        $this->forgetUsers();
        parent::tearDown();
    }

    /**
     * The arena of the tests has both systems: a new installation knows EVO-5 only, and no game mode can be given to
     * an EVO-6 game without an EVO-6 system.
     */
    private function addEvo6(): void {
        if (System::getForType(SystemType::EVO6) !== []) {
            return;
        }
        $system = new System();
        $system->name = 'Evo6';
        $system->type = SystemType::EVO6;
        self::assertTrue($system->save());
        $this->system = $system->id;
        ModelRepository::clearInstances();
    }

    /** @param class-string $type */
    private function replace(string $type, object $double): void {
        $container = App::getContainer();
        $name = $container->findByType($type)[0];
        $this->replaced[$name] = $container->getService($name);
        $container->removeService($name);
        $container->addService($name, $double);
    }

    /** The services that hold a replaced one are built again. */
    private function forgetUsers(): void {
        $container = App::getContainer();
        $types = [
            EventService::class,
            AsyncCommandBus::class,
            CommandBus::class,
            AssignGameModeCommandHandler::class,
            SetGameGroupCommandHandler::class,
            HandleCommandTask::class,
            GameHelpers::class,
            Games::class,
            // The import from the games list, whose events show that the recording works
            ResultFileImportFinalizer::class,
            ImportResultFileCommandHandler::class,
            ImportService::class,
            PackIntake::class,
            Results::class,
        ];
        foreach ($types as $type) {
            foreach ($container->findByType($type) as $name) {
                $container->removeService($name);
            }
        }
    }

    /** A game mode of the arena's own: a row without a class in the code */
    private function addMode(int $id, string $name, string $systems): void {
        DB::insert(AbstractMode::TABLE, ['id_mode' => $id, 'name' => $name, 'type' => 'TEAM', 'systems' => $systems]);
        $this->modes[] = $id;
        GameModeFactory::clearStaticCache();
    }

    /**
     * Imports golden result files and marks the games as sent to LaserLiga.
     *
     * @param array<string, string> $games Name in the world => name of a golden result file
     */
    private function arrange(array $games): void {
        $this->world = PageWorld::create($games);
        foreach (array_keys($games) as $name) {
            $this->markSent($name);
        }
        $this->tasks->clear();
        $this->hub->published = [];
    }

    private function markSent(string $name): void {
        $game = $this->world()->game($name);
        DB::update($game::TABLE, ['sync' => 1], ['[code] = %s', $game->code]);
        $game->clearCache();
        DB::delete(OutboxRepository::TABLE, ['1 = 1']);
        ModelRepository::clearInstances();
    }

    private function world(): PageWorld {
        return $this->world ?? self::fail('No game was arranged');
    }

    /** Switches the LaserLiga outbox on, as `LIGA_OUTBOX=true` does. */
    private function switchOutboxOn(): void {
        $config = App::getServiceByType(Config::class);
        $this->config = $this->configValues()->getValue($config);
        $values = $this->config;
        $values['ENV']['LIGA_OUTBOX'] = 'true';
        $this->configValues()->setValue($config, $values);
    }

    private function configValues(): ReflectionProperty {
        return new ReflectionProperty(Config::class, 'config');
    }

    /** A group made the way the games list makes it */
    private function newGroup(string $name): int {
        $response = InProcessClient::send('POST', '/gameGroups', json_encode(['name' => $name], JSON_THROW_ON_ERROR));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        ModelRepository::clearInstances();
        return (int) $this->decode((string) $response->getBody())['id'];
    }

    /** No hand edit tells the browsers anything: no event for the Mercure hub. */
    private function assertNoEvents(): void {
        self::assertSame([], $this->hub->published);
    }

    /** @return list<string> Codes of the games waiting in the outbox, replaced by their names */
    private function outbox(): array {
        $rows = DB::select(OutboxRepository::TABLE, '*')->fetchAll(cache: false);
        return array_values($this->world()->anonymise(array_map(static fn ($row) => $row->entity, $rows)));
    }

    /**
     * A POST of a script of the games list to `/api/games/{code}/{action}`.
     *
     * @param array<string, mixed>|null $body
     *
     * @return array{int, array<array-key, mixed>} Status and the answer
     */
    private function post(string $name, string $action, ?array $body = null): array {
        return $this->postCode($this->world()->code($name), $action, $body);
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array{int, array<array-key, mixed>}
     */
    private function postCode(string $code, string $action, ?array $body = null): array {
        $response = InProcessClient::send(
            'POST',
            '/api/games/' . $code . '/' . $action,
            $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR),
        );
        return [$response->getStatusCode(), $this->decode((string) $response->getBody())];
    }

    /** @return array<array-key, mixed> */
    private function decode(string $json): array {
        $data = json_decode($json, true);
        self::assertIsArray($data, $json);
        return $data;
    }

    /**
     * Runs the queued tasks, in the order they were pushed, each as a fresh request of the jobs worker.
     *
     * @return list<string> The commands run, with what their handlers returned
     */
    private function runQueuedTasks(): array {
        $ran = [];
        while (($task = $this->tasks->shift()) !== null) {
            [$dispatcher, $payload] = $task;
            self::assertSame(HandleCommandTask::class, $dispatcher);
            self::assertInstanceOf(HandleCommandPayload::class, $payload);
            ModelRepository::clearInstances();
            $bus = App::getServiceByType(CommandBus::class);
            $result = $bus->dispatch($payload->command);
            $class = $payload->command::class;
            $ran[] = substr($class, (int) strrpos($class, '\\') + 1, -strlen('Command')) . ':' . json_encode($result);
        }
        ModelRepository::clearInstances();
        return $ran;
    }

    /**
     * The game as the API gives it, reduced to what a hand edit may change. Teams are keyed by colour, players by vest.
     *
     * @return array<string, mixed>
     */
    private function state(string $name): array {
        $response = InProcessClient::send('GET', '/api/games/' . $this->world()->code($name));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $game = $this->decode((string) $response->getBody());
        ModelRepository::clearInstances();

        $teams = [];
        foreach ($game['teams'] as $team) {
            $teams[$team['color']] = [
                'name'     => $team['name'],
                'score'    => $team['score'],
                'position' => $team['position'],
            ];
        }
        ksort($teams);
        $players = [];
        foreach ($game['players'] as $player) {
            $players[$player['vest']] = [
                'name'        => $player['name'],
                'user'        => $player['user']['code'] ?? null,
                'team'        => $player['team']['color'] ?? null,
                'score'       => $player['score'],
                'scoreBonus'  => $player['scoreBonus'],
                'scorePowers' => $player['scorePowers'],
                'scoreMines'  => $player['scoreMines'],
                'skill'       => $player['skill'],
                'position'    => $player['position'],
            ];
        }
        ksort($players);

        return [
            'gameType' => $game['gameType'],
            'mode'     => $game['mode'] === null ? null : [
                'id'   => $game['mode']['id'],
                'name' => $game['mode']['name'],
                'type' => $game['mode']['type'],
            ],
            'modeName' => $game['modeName'],
            'group'    => $game['group']['name'] ?? null,
            'sync'     => $game['sync'],
            'teams'    => $teams,
            'players'  => $players,
        ];
    }

    /**
     * @param array<string, mixed> $state A {@see state()}
     *
     * @return array<int, int> One value of every player, by vest
     */
    private static function column(array $state, string $key): array {
        return array_map(static fn (array $player) => $player[$key], $state['players']);
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return array<int, int> Team scores by colour
     */
    private static function teamScores(array $state): array {
        return array_map(static fn (array $team) => $team['score'], $state['teams']);
    }

    /**
     * Writes the printed results of a game into the print cache, as printing it did.
     */
    private function cachePrint(string $name): void {
        $print = App::getServiceByType(ResultPrintService::class);
        $html = $print->getHtmlFilePath($this->world()->game($name), 1, 'graphical');
        foreach ([$html, substr($html, 0, -4) . 'pdf'] as $file) {
            file_put_contents($file, 'printed before the edit');
            $this->printFiles[] = $file;
        }
        ModelRepository::clearInstances();
    }

    /** @return int How many of the cached prints are left */
    private function cachedPrints(): int {
        clearstatcache();
        return count(array_filter($this->printFiles, is_file(...)));
    }

    /**
     * Where each player belongs by score, players with the same score in any order: what a ranking of these scores
     * allows.
     *
     * @param array<string, mixed> $state
     */
    private static function rankedByScore(array $state): bool {
        $players = array_values($state['players']);
        usort($players, static fn (array $a, array $b) => $a['position'] <=> $b['position']);
        $scores = array_column($players, 'score');
        $sorted = $scores;
        rsort($sorted);
        return $scores === $sorted;
    }

    /** Compares with `tests/Golden/pages/hand-edits/{name}.golden.json`; `UPDATE_PAGE_GOLDEN=1` records it. */
    private function assertGolden(string $name, array $state): void {
        PageGolden::assert('hand-edits/' . $name, $state);
    }
}
