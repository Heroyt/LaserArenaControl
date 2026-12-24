<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Agent\Results\AgentResultUploader;
use App\Agent\Results\CommandBusResultImportDispatcher;
use App\Cli\Commands\Games\ImportGameCommand;
use App\Core\App;
use App\Core\Info;
use App\CQRS\CommandHandlers\ImportResultFileCommandHandler;
use App\CQRS\CommandHandlers\ScanResultsDirectoryCommandHandler;
use App\CQRS\Commands\ImportResultFileCommand;
use App\CQRS\Commands\ScanResultsDirectoryCommand;
use App\Cron\ResultsImportJob;
use App\DataObjects\Import\ImportResultFileCommandResult;
use App\DataObjects\Import\ResultFileImportState;
use App\DataObjects\Import\ResultFileImportStatus;
use App\DataObjects\Import\ResultsScanResult;
use App\Devices\Device;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use App\Game\Application\DomainImportShadow;
use App\GameModels\Factory\GameFactory;
use App\Services\ResultContentRetention;
use App\Services\ResultFileImporter;
use App\Services\ResultFileImportStateRepository;
use App\Services\ResultFileSettling;
use App\Services\ResultPrintService;
use App\Services\ResultsDirectoryScanner;
use App\Services\ResultsPrecacheService;
use DateTimeImmutable;
use Lsr\Caching\Cache;
use Lsr\CQRS\CommandBus;
use Lsr\CQRS\CommandInterface;
use Lsr\Db\DB;
use Lsr\Roadrunner\Tasks\TaskProducer;
use Lsr\Scheduler\SchedulerJobContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Redis;
use RuntimeException;
use Spiral\RoadRunner\Metrics\Metrics;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Tests\Support\Agent\RecordingResultImportDispatcher;

/**
 * A result file never stays unimported because of timing or a restart: through the scan job and the upload of the
 * agent, a result read before its game-over time and an import that was lost, cut off or failed are imported later,
 * once, and files that never finish are left alone.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`. The job queue is
 * replaced, the job and the handler share a clock the test moves.
 */
final class ResultImportRetryTest extends TestCase
{
    private const string GOLDEN = __DIR__ . '/../Golden/games/';
    /** Play ended 2018-01-15 15:56:38, game-over time 5 s. */
    private const string PLAYED = 'evo5-0504006-0615_archive-2-solo-dubstep.game';
    /** A finished game in which no pack was downloaded. */
    private const string EMPTY = 'evo5-0504013-0571-0-team-default.game';
    /** Five players of two teams, with hits. */
    private const string TEAMS = 'evo5-0504006-0616_archive-3-team-tma.game';

    private string $dir;
    private MockClock $clock;
    private Device $device;
    private object $precache;
    private RecordingResultImportDispatcher $uploads;
    private ResultsImportJob $job;
    /** @var list<ImportResultFileCommandResult> */
    private array $imports = [];
    /** @var list<string> */
    private array $pathHashes = [];
    private int $lastGameId;
    /** The importer of the next import the queue runs, to make that one fail. */
    private ?ResultFileImporter $nextImporter = null;

    protected function setUp(): void {
        $this->dir = sys_get_temp_dir() . '/lac-import-retry-' . uniqid('', true);
        mkdir($this->dir);
        $this->dir = (string) realpath($this->dir);
        // After everything this test queues with the real time
        $this->clock = new MockClock(new DateTimeImmutable('+1 second'));
        Info::set('evo5-game-started', null);
        $this->lastGameId = (int) DB::select('evo5_games', 'MAX([id_game])')->fetchSingle(false);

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

        $registry = App::getServiceByType(DeviceRegistry::class);
        self::assertInstanceOf(DeviceRegistry::class, $registry);
        $this->device = $registry->register(DeviceType::AGENT, 'integration test', 1)->device;
        $this->uploads = new RecordingResultImportDispatcher(
            $container->createInstance(CommandBusResultImportDispatcher::class),
        );
        $this->job = $this->job();
    }

    protected function tearDown(): void {
        $container = App::getContainer();
        $container->removeService('resultPrecache');
        $container->addService('resultPrecache', $this->precache);
        foreach (DB::select('evo5_games', '[id_game]')->where('[id_game] > %i', $this->lastGameId)->fetchAll(cache: false) as $row) {
            GameFactory::getById((int) $row->id_game, ['system' => 'evo5'])?->delete();
        }
        foreach ($this->pathHashes as $pathHash) {
            DB::delete(ResultFileImportStateRepository::TABLE, ['path_hash = %s', $pathHash]);
        }
        DB::delete('devices', ['id_device = %i', $this->device->id]);
        Info::set('evo5-game-started', null);
        array_map(unlink(...), glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    #[Test]
    public function a_final_file_read_before_its_game_over_time_is_imported_once_after_it(): void {
        // 2 s after the end of play, the game-over time is 5 s
        $this->clock = new MockClock(new DateTimeImmutable('2018-01-15 15:56:40'));
        $this->job = $this->job();
        $file = $this->resultsFile(self::golden(self::PLAYED));

        $this->tick();
        $this->tick();
        self::assertSame([ResultFileImportStatus::STARTED], array_column($this->imports, 'status'));

        $this->clock->sleep(3);
        $this->tick();
        self::assertCount(1, $this->imports, 'the game-over time has not passed yet');

        $this->clock->sleep(1);
        $this->tick();
        $this->tick();
        self::assertSame(
            [ResultFileImportStatus::STARTED, ResultFileImportStatus::IMPORTED],
            array_column($this->imports, 'status'),
        );
        self::assertSame(1, $this->storedGames());
        self::assertSame(ResultFileImportStatus::IMPORTED, $this->state(sha1($file))->status);
    }

    #[Test]
    public function an_upload_read_before_its_game_over_time_is_imported_once_after_it(): void {
        $this->clock = new MockClock(new DateTimeImmutable('2018-01-15 15:56:40'));
        $this->job = $this->job();
        $command = $this->upload(self::golden(self::PLAYED));
        self::assertSame(ResultFileImportStatus::STARTED, $this->runImport($command)->status);
        $this->tick();
        self::assertCount(1, $this->imports);

        $this->clock->sleep(10);
        $this->tick();
        $this->tick();

        self::assertSame(
            [ResultFileImportStatus::STARTED, ResultFileImportStatus::IMPORTED],
            array_column($this->imports, 'status'),
        );
        self::assertSame(1, $this->storedGames());
        self::assertNull($this->state($command->pathHash)->content, 'the content is kept only until the import is done');
    }

    /**
     * What happens to the queued job of an upload, and how long LAC leaves it before it takes the file back.
     *
     * @return iterable<string, array{string, int, ResultFileImportStatus}>
     */
    public static function failedJobs(): iterable {
        yield 'lost with a restart' => ['lost', 121, ResultFileImportStatus::QUEUED];
        yield 'dropped on a held lock' => ['locked', 121, ResultFileImportStatus::QUEUED];
        yield 'failed' => ['failed', 121, ResultFileImportStatus::FAILED];
        yield 'cut off while processing' => ['cut off', 301, ResultFileImportStatus::PROCESSING];
    }

    #[Test]
    #[DataProvider('failedJobs')]
    public function an_upload_whose_job_did_not_import_it_is_imported_later_once(
        string                 $fate,
        int                    $after,
        ResultFileImportStatus $left,
    ): void {
        $command = $this->upload(self::golden(self::PLAYED));
        match ($fate) {
            'locked' => $this->runWhileLocked($command),
            'failed' => self::assertSame(ResultFileImportStatus::FAILED, $this->runFailing($command)),
            'cut off' => $this->repository()->markProcessing($command->toVersion(), $this->clock->now()),
            default => null,
        };
        $this->imports = [];
        self::assertSame($left, $this->state($command->pathHash)->status);

        $this->clock->sleep($after - 10);
        $this->tick();
        self::assertSame([], $this->imports, 'the job may only be slow');

        $this->clock->sleep(10);
        $this->tick();
        $this->clock->sleep(3600);
        $this->tick();

        self::assertSame([ResultFileImportStatus::IMPORTED], array_column($this->imports, 'status'));
        self::assertSame(1, $this->storedGames());
    }

    #[Test]
    public function a_job_that_was_only_slow_does_not_import_the_file_a_second_time(): void {
        $command = $this->upload(self::golden(self::PLAYED));
        $this->clock->sleep(121);
        $this->tick();
        self::assertSame([ResultFileImportStatus::IMPORTED], array_column($this->imports, 'status'));

        $late = $this->runImport($command);

        self::assertSame(ResultFileImportStatus::SKIPPED, $late->status);
        self::assertSame('already-processed', $late->event);
        self::assertSame(1, $this->storedGames());
    }

    #[Test]
    public function a_job_that_never_gets_through_is_given_up(): void {
        $command = $this->upload(self::golden(self::PLAYED));
        $queued = 0;
        $bus = $this->createStub(CommandBus::class);
        $bus->method('dispatchAsync')->willReturnCallback(static function () use (&$queued): void {
            $queued++;
        });
        $this->job = $this->job($bus);

        for ($i = 0; $i < 30; $i++) {
            $this->clock->sleep(121);
            $this->tick();
        }

        self::assertSame(ResultFileImportStateRepository::MAX_ATTEMPTS, $queued);
        self::assertSame(ResultFileImportStatus::QUEUED, $this->state($command->pathHash)->status);
    }

    /**
     * @return iterable<string, array{string, ResultFileImportStatus}>
     */
    public static function filesWithoutResults(): iterable {
        $played = self::golden(self::PLAYED);
        // Loaded or running: no end of play, no download of scores
        $running = str_replace(
            ['20180115155639,2}', '20180115155638,20180115155643}'],
            ['20000101000000,2}', '20000101000000,20000101000000}'],
            $played,
        );
        yield 'a game stopped without results' => [$running, ResultFileImportStatus::LOADED];
        yield 'a loaded game never played' => [
            str_replace('20180115154138', '20000101000000', $running),
            ResultFileImportStatus::LOADED,
        ];
        yield 'a game nobody shot in' => [self::golden(self::EMPTY), ResultFileImportStatus::SKIPPED];
    }

    #[Test]
    #[DataProvider('filesWithoutResults')]
    public function a_file_without_results_is_not_tried_again(string $content, ResultFileImportStatus $status): void {
        $command = $this->upload($content);
        self::assertSame($status, $this->runImport($command)->status);

        $this->clock->sleep(86400);
        $this->tick();
        $this->tick();

        self::assertCount(1, $this->imports);
    }

    #[Test]
    public function a_file_without_results_in_the_folder_is_given_up(): void {
        $file = $this->resultsFile(self::filesWithoutResults()->current()[0]);
        $this->tick();
        $this->tick();
        self::assertSame([ResultFileImportStatus::LOADED], array_column($this->imports, 'status'));

        // A day later, the server started again twice: each start looks at the whole folder.
        $this->clock->sleep(86400);
        for ($start = 0; $start < 2; $start++) {
            DB::update(
                ResultFileImportStateRepository::TABLE,
                ['queued_at' => new DateTimeImmutable('-1 day')],
                ['path_hash = %s', sha1($file)],
            );
            $this->job = $this->job();
            $this->tick();
            $this->tick();
        }

        self::assertSame(
            [ResultFileImportStatus::LOADED, ResultFileImportStatus::SKIPPED],
            array_column($this->imports, 'status'),
        );
    }

    #[Test]
    public function states_left_from_before_an_update_are_not_read_again(): void {
        // Rows written before the update have neither a content nor a time to read them again.
        $command = $this->upload(self::golden(self::PLAYED));
        DB::update(ResultFileImportStateRepository::TABLE, ['content' => null], ['path_hash = %s', $command->pathHash]);

        foreach (['queued', 'processing', 'loaded', 'started', 'failed'] as $status) {
            DB::update(
                ResultFileImportStateRepository::TABLE,
                ['status' => $status, 'queued_at' => new DateTimeImmutable('-2 days'), 'processing_started_at' => new DateTimeImmutable('-2 days')],
                ['path_hash = %s', $command->pathHash],
            );
            $this->tick();
        }

        self::assertSame([], $this->imports);
    }

    #[Test]
    public function the_content_of_an_upload_that_was_never_imported_is_removed_after_two_weeks(): void {
        // The queue never runs a job: nothing is imported.
        $queue = $this->createStub(CommandBus::class);
        $this->job = $this->job($queue);

        $exhausted = $this->upload(self::golden(self::PLAYED), 'exhausted.game');
        DB::update(
            ResultFileImportStateRepository::TABLE,
            ['attempts' => ResultFileImportStateRepository::MAX_ATTEMPTS],
            ['path_hash = %s', $exhausted->pathHash],
        );
        $unfinished = $this->upload(self::filesWithoutResults()->current()[0], 'unfinished.game');
        self::assertSame(ResultFileImportStatus::LOADED, $this->runImport($unfinished)->status);

        $this->clock->sleep(2 * 86400);
        $later = $this->upload(self::golden(self::PLAYED) . "\n", 'later.game');
        DB::update(
            ResultFileImportStateRepository::TABLE,
            ['attempts' => ResultFileImportStateRepository::MAX_ATTEMPTS],
            ['path_hash = %s', $later->pathHash],
        );

        $this->clock->sleep(11 * 86400);
        $this->tick();
        self::assertNotNull($this->state($exhausted->pathHash)->content, '13 days after the last attempt');

        $this->clock->sleep(2 * 86400);
        $this->tick();
        self::assertNull($this->state($exhausted->pathHash)->content);
        self::assertNull($this->state($unfinished->pathHash)->content);
        self::assertSame(ResultFileImportStatus::LOADED, $this->state($unfinished->pathHash)->status, 'the row stays');
        self::assertNotNull($this->state($later->pathHash)->content, '13 days after the last attempt');

        // Old content is looked for once an hour, not at every run.
        $this->clock->sleep(2 * 86400 - 1800);
        $this->tick();
        self::assertNull($this->state($later->pathHash)->content);
        DB::update(
            ResultFileImportStateRepository::TABLE,
            ['content' => 'x'],
            ['path_hash = %s', $later->pathHash],
        );
        $this->clock->sleep(1800);
        $this->tick();
        self::assertNotNull($this->state($later->pathHash)->content);
        $this->clock->sleep(1800);
        $this->tick();
        self::assertNull($this->state($later->pathHash)->content);
    }

    #[Test]
    public function the_command_imports_the_stored_content_of_an_upload_once(): void {
        $upload = $this->upload(self::golden(self::PLAYED), 'by-hand.game');
        self::assertSame(ResultFileImportStatus::FAILED, $this->runFailing($upload));
        $command = new CommandTester(App::getContainer()->createInstance(ImportGameCommand::class));
        $arguments = ['directory' => 'by-hand.game', '--force' => true];

        self::assertSame(Command::SUCCESS, $command->execute($arguments), $command->getDisplay());
        self::assertSame(1, $this->storedGames());
        self::assertSame(ResultFileImportStatus::IMPORTED, $this->state($upload->pathHash)->status);

        // By the stored path too: no content is left to import.
        self::assertSame(Command::FAILURE, $command->execute(['directory' => $upload->path] + $arguments));
        self::assertSame(1, $this->storedGames());
    }

    #[Test]
    public function the_content_is_kept_two_weeks_after_the_last_attempt_also_one_by_hand(): void {
        $upload = $this->upload(self::golden(self::PLAYED));
        DB::update(
            ResultFileImportStateRepository::TABLE,
            ['attempts' => ResultFileImportStateRepository::MAX_ATTEMPTS],
            ['path_hash = %s', $upload->pathHash],
        );

        // Thirteen days later somebody tries it by hand, and it fails again.
        $this->clock->sleep(13 * 86400);
        self::assertSame(ResultFileImportStatus::FAILED, $this->runFailing($upload));

        $this->clock->sleep(13 * 86400);
        $this->tick();
        self::assertNotNull($this->state($upload->pathHash)->content);

        $this->clock->sleep(2 * 86400);
        $this->tick();
        self::assertNull($this->state($upload->pathHash)->content);
    }

    #[Test]
    public function the_command_only_queues_a_stored_upload_with_async(): void {
        $upload = $this->upload(self::golden(self::PLAYED), 'by-hand.game');
        $queued = [];
        $bus = $this->createMock(CommandBus::class);
        $bus->expects($this->never())->method('dispatch');
        $bus->expects($this->once())->method('dispatchAsync')->willReturnCallback(
            static function (CommandInterface $command) use (&$queued): void {
                $queued[] = $command;
            },
        );
        $command = new CommandTester(App::getContainer()->createInstance(ImportGameCommand::class, ['commandBus' => $bus]));

        self::assertSame(Command::SUCCESS, $command->execute(['directory' => 'by-hand.game', '--async' => true]));

        self::assertInstanceOf(ImportResultFileCommand::class, $queued[0]);
        self::assertSame([$upload->version, $upload->content], [$queued[0]->version, $queued[0]->content]);
    }

    #[Test]
    public function the_command_imports_a_stored_upload_in_a_process_of_its_own_with_isolate(): void {
        // A game nobody shot in, with a byte that is not UTF-8 as the console writes them.
        $content = str_replace('Description of the new profile', "Descripti\xF3n", self::golden(self::EMPTY));
        $upload = $this->upload($content, 'by-hand.game');
        $bus = $this->createMock(CommandBus::class);
        $bus->expects($this->never())->method('dispatch');
        $bus->expects($this->never())->method('dispatchAsync');
        $command = new CommandTester(App::getContainer()->createInstance(ImportGameCommand::class, ['commandBus' => $bus]));

        self::assertSame(
            Command::SUCCESS,
            $command->execute(['directory' => 'by-hand.game', '--isolate' => true]),
            $command->getDisplay(),
        );

        self::assertSame(ResultFileImportStatus::SKIPPED, $this->state($upload->pathHash)->status, $command->getDisplay());
        self::assertSame('empty', $this->state($upload->pathHash)->lastEvent);
    }

    /**
     * The two ways a file comes in, each with the two steps that follow the save of the game in the importer.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function failuresAfterTheSave(): iterable {
        foreach (['upload', 'folder'] as $way) {
            yield $way . ', the domain import' => [$way, 'domainImport'];
            yield $way . ', clearing the running game' => [$way, 'cache'];
        }
    }

    #[Test]
    #[DataProvider('failuresAfterTheSave')]
    public function a_failure_after_the_game_was_saved_is_retried_into_the_same_game(string $way, string $step): void {
        $failing = $step === 'cache' ? $this->createStub(Cache::class) : $this->createStub(DomainImportShadow::class);
        $failing->method($step === 'cache' ? 'clean' : 'run')->willThrowException(new RuntimeException('It broke here.'));
        $importer = App::getContainer()->createInstance(ResultFileImporter::class, [$step => $failing]);

        if ($way === 'upload') {
            $pathHash = $this->upload(self::golden(self::TEAMS))->pathHash;
            $this->runImport($this->uploads->queued[0], $importer);
        } else {
            $pathHash = sha1($this->resultsFile(self::golden(self::TEAMS)));
            $this->nextImporter = $importer;
            $this->tick();
            $this->tick();
        }
        self::assertSame(ResultFileImportStatus::FAILED, $this->state($pathHash)->status);
        self::assertSame('It broke here.', $this->state($pathHash)->lastError);
        $saved = $this->storedRows();
        self::assertSame([1, 5, 2], [count($saved['games']), count($saved['players']), count($saved['teams'])]);

        // The game is still the running one: clearing it is one of the steps the failure skipped.
        $code = $saved['games'][0]['code'];
        Info::set('evo5-game-started', GameFactory::getByCode($code));

        // The retry: the job takes the upload back; the folder is looked at again, here after a restart.
        $this->clock->sleep(121);
        $this->job = $this->job();
        $this->tick();
        $this->tick();

        self::assertSame(ResultFileImportStatus::IMPORTED, $this->state($pathHash)->status);
        self::assertSame($code, $this->state($pathHash)->lastGameCode);
        self::assertEquals($saved, $this->storedRows(), 'the same game, players, teams and hits');
        self::assertNull(Info::get('evo5-game-started'));
    }

    /** @return array<string, list<array<string, mixed>>> What the database holds of the games of this test */
    private function storedRows(): array {
        $games = '(SELECT [id_game] FROM [evo5_games] WHERE [id_game] > %i)';
        $queries = [
            'games'   => DB::select('evo5_games', '[id_game], [code], [start]')->where('[id_game] > %i', $this->lastGameId),
            'players' => DB::select('evo5_players', '[id_player], [id_game], [id_team], [vest], [score]')
                ->where('[id_game] IN ' . $games, $this->lastGameId)->orderBy('id_player'),
            'teams'   => DB::select('evo5_teams', '[id_team], [id_game], [name], [score]')
                ->where('[id_game] IN ' . $games, $this->lastGameId)->orderBy('id_team'),
            'hits'    => DB::select('evo5_hits', '[id_player], [id_target], [count]')
                ->where('[id_player] IN (SELECT [id_player] FROM [evo5_players] WHERE [id_game] > %i)', $this->lastGameId)
                ->orderBy('id_player')->orderBy('id_target'),
        ];

        return array_map(
            static fn ($query): array => array_map(
                static fn ($row): array => $row->toArray(),
                array_values($query->fetchAll(cache: false)),
            ),
            $queries,
        );
    }

    private static function golden(string $file): string {
        $content = file_get_contents(self::GOLDEN . $file);
        self::assertIsString($content);
        return $content;
    }

    /** A file in the watched folder, written a while ago. */
    private function resultsFile(string $content): string {
        $file = $this->dir . '/0615.game';
        file_put_contents($file, $content);
        touch($file, time() - 30);
        $this->pathHashes[] = sha1($file);
        return $file;
    }

    /** The upload of the agent, answered as queued; the queued command is returned, not run. */
    private function upload(string $content, string $name = '0615.game'): ImportResultFileCommand {
        $uploader = App::getContainer()->createInstance(
            AgentResultUploader::class,
            ['dispatcher' => $this->uploads, 'clock' => $this->clock],
        );
        $outcome = $uploader->upload($this->device, $name, null, $content);
        self::assertSame(202, $outcome->status, (string) json_encode($outcome->body));
        $command = $this->uploads->queued[array_key_last($this->uploads->queued)];
        $this->pathHashes[] = $command->pathHash;
        return $command;
    }

    private function runImport(ImportResultFileCommand $command, ?ResultFileImporter $importer = null): ImportResultFileCommandResult {
        $arguments = ['clock' => $this->clock];
        if ($importer !== null) {
            $arguments['importer'] = $importer;
        }
        $handler = App::getContainer()->createInstance(ImportResultFileCommandHandler::class, $arguments);
        return $this->imports[] = $handler->handle($command);
    }

    private function runWhileLocked(ImportResultFileCommand $command): void {
        $factory = App::getServiceByType(LockFactory::class);
        self::assertInstanceOf(LockFactory::class, $factory);
        $lock = $factory->createLock('result-file-import-' . $command->pathHash, 60);
        self::assertTrue($lock->acquire());
        try {
            self::assertSame('locked', $this->runImport($command)->event);
        } finally {
            $lock->release();
        }
    }

    private function runFailing(ImportResultFileCommand $command): ResultFileImportStatus {
        $importer = $this->createStub(ResultFileImporter::class);
        $importer->method('parseContent')->willThrowException(new RuntimeException('The database went away.'));
        return $this->runImport($command, $importer)->status;
    }

    private function repository(): ResultFileImportStateRepository {
        $repository = App::getServiceByType(ResultFileImportStateRepository::class);
        self::assertInstanceOf(ResultFileImportStateRepository::class, $repository);
        return $repository;
    }

    private function state(string $pathHash): ResultFileImportState {
        $state = $this->repository()->findByPathHash($pathHash);
        self::assertNotNull($state);
        return $state;
    }

    private function storedGames(): int {
        return (int) DB::select('evo5_games', 'COUNT(*)')->where('[id_game] > %i', $this->lastGameId)->fetchSingle(false);
    }

    private function tick(): void {
        $this->job->run(new SchedulerJobContext('resultsImport', new DateTimeImmutable(), null));
    }

    /**
     * The job with the real scan and import; only the job queue is replaced, so a queued import runs at once.
     */
    private function job(?CommandBus $queue = null): ResultsImportJob {
        $scanner = App::getServiceByType(ResultsDirectoryScanner::class);
        $lockFactory = App::getServiceByType(LockFactory::class);
        self::assertInstanceOf(ResultsDirectoryScanner::class, $scanner);
        self::assertInstanceOf(LockFactory::class, $lockFactory);

        if ($queue === null) {
            $queue = $this->createStub(CommandBus::class);
            $queue->method('dispatchAsync')->willReturnCallback(function (CommandInterface $command): void {
                self::assertInstanceOf(ImportResultFileCommand::class, $command);
                $this->runImport($command, $this->nextImporter);
                $this->nextImporter = null;
            });
        }
        $handler = new ScanResultsDirectoryCommandHandler($scanner, $queue);
        $bus = $this->createStub(CommandBus::class);
        $bus->method('dispatch')->willReturnCallback(function (CommandInterface $command) use ($handler): ResultsScanResult {
            self::assertInstanceOf(ScanResultsDirectoryCommand::class, $command);
            // Only the folder of this test: a configured system may point at a real one.
            return $command->dir === $this->dir . '/'
                ? $handler->handle($command)
                : new ResultsScanResult(dir: $command->dir, seen: 0, queued: 0, unchanged: 0, invalid: 0);
        });
        $bus->method('dispatchAsync')->willReturnCallback($queue->dispatchAsync(...));

        return new ResultsImportJob(
            $bus,
            new ResultFileSettling(settleSeconds: 0, recheckSeconds: 3600),
            $scanner,
            App::getContainer()->createInstance(ResultContentRetention::class),
            $this->clock,
            $lockFactory,
            $this->createStub(Metrics::class),
            [$this->dir],
        );
    }
}
