<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\Info;
use App\CQRS\CommandHandlers\ScanResultsDirectoryCommandHandler;
use App\CQRS\Commands\ImportResultFileCommand;
use App\CQRS\Commands\ScanResultsDirectoryCommand;
use App\Cron\ResultsImportJob;
use App\DataObjects\Import\ImportResultFileCommandResult;
use App\DataObjects\Import\ResultFileImportStatus;
use App\DataObjects\Import\ResultsScanResult;
use App\GameModels\Factory\GameFactory;
use App\Services\ResultFileImportStateRepository;
use App\Services\ResultFileSettling;
use App\Services\ResultPrintService;
use App\Services\ResultsDirectoryScanner;
use App\Services\ResultsPrecacheService;
use DateTimeImmutable;
use Lsr\CQRS\CommandBus;
use Lsr\CQRS\CommandInterface;
use Lsr\Db\DB;
use Lsr\Roadrunner\Tasks\TaskProducer;
use Lsr\Scheduler\SchedulerJobContext;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Redis;
use Spiral\RoadRunner\Metrics\Metrics;
use Symfony\Component\Lock\LockFactory;

/**
 * The periodic scan of the results folders: a file is imported once it stops changing, only once, and again when the
 * console rewrites it.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`. The import
 * state rows and the game this test creates are removed again.
 */
final class ResultsImportJobTest extends TestCase
{
    private const string PLAYED = __DIR__ . '/../Golden/games/evo5-0504006-0615_archive-2-solo-dubstep.game';

    private string $dir;
    private string $file;
    private object $precache;
    private ResultsImportJob $job;
    /** @var list<ImportResultFileCommandResult> */
    private array $imports = [];
    private int $lastGameId;

    protected function setUp(): void {
        $this->dir = sys_get_temp_dir() . '/lac-results-job-' . uniqid('', true);
        mkdir($this->dir);
        $this->dir = (string) realpath($this->dir);
        $this->file = $this->dir . '/0615.game';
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

        $this->job = $this->job();
    }

    protected function tearDown(): void {
        $container = App::getContainer();
        $container->removeService('resultPrecache');
        $container->addService('resultPrecache', $this->precache);
        foreach ($this->imports as $import) {
            $game = $import->gameCode === null ? null : GameFactory::getByCode($import->gameCode);
            // Only the game this test created: an import into a database that has the game already updates that one.
            if ($game !== null && $game->id > $this->lastGameId) {
                $game->delete();
            }
        }
        DB::delete(ResultFileImportStateRepository::TABLE, ['path_hash = %s', sha1($this->file)]);
        Info::set('evo5-game-started', null);
        @unlink($this->file);
        rmdir($this->dir);
    }

    #[Test]
    public function a_file_is_imported_once_after_it_stops_changing_and_again_when_rewritten(): void {
        $content = (string) file_get_contents(self::PLAYED);
        file_put_contents($this->file, $content);
        touch($this->file, time() - 30);

        // First look: the console may still be writing the file.
        $this->tick();
        self::assertSame([], $this->imports);

        $this->tick();
        self::assertSame([ResultFileImportStatus::IMPORTED], array_column($this->imports, 'status'));
        $code = $this->imports[0]->gameCode;
        self::assertNotNull($code);

        $this->tick();
        $this->tick();
        self::assertCount(1, $this->imports);

        // A later version of the same game (the console writes the final scores minutes after the game).
        file_put_contents($this->file, $content . "\n");
        $this->tick();
        self::assertCount(1, $this->imports);
        $this->tick();
        self::assertSame(
            [ResultFileImportStatus::IMPORTED, ResultFileImportStatus::IMPORTED],
            array_column($this->imports, 'status'),
        );
        self::assertSame($code, $this->imports[1]->gameCode);
        self::assertSame(1, DB::select('evo5_games', 'COUNT(*)')->where('code = %s', $code)->fetchSingle(false));
    }

    #[Test]
    public function a_scan_running_elsewhere_is_not_overlapped(): void {
        file_put_contents($this->file, (string) file_get_contents(self::PLAYED));
        $factory = App::getServiceByType(LockFactory::class);
        self::assertInstanceOf(LockFactory::class, $factory);
        $lock = $factory->createLock('results-directory-scan', 60);
        self::assertTrue($lock->acquire());

        try {
            $this->tick();
            $this->tick();
            self::assertSame([], $this->imports);
        } finally {
            $lock->release();
        }
    }

    #[Test]
    public function the_lock_is_held_for_a_scan_longer_than_it_lasts_without_renewal(): void {
        $files = [];
        foreach (['0001', '0002', '0003'] as $number) {
            $files[] = $file = $this->dir . '/' . $number . '.game';
            file_put_contents($file, 'x');
        }
        $factory = App::getServiceByType(LockFactory::class);
        self::assertInstanceOf(LockFactory::class, $factory);

        // What a competing process got during each batch; asserted after the run, the job catches what a dispatch throws.
        $takenByAnother = [];
        $bus = $this->createStub(CommandBus::class);
        $bus->method('dispatch')->willReturnCallback(
            function (ScanResultsDirectoryCommand $command) use ($factory, &$takenByAnother): ResultsScanResult {
                if ($command->dir === $this->dir . '/') {
                    // Each batch takes more than half of the lock's lifetime.
                    usleep(600_000);
                    $takenByAnother[] = $factory->createLock('results-directory-scan', 1)->acquire();
                }
                return new ResultsScanResult(dir: $command->dir, seen: 0, queued: 0, unchanged: 0, invalid: 0);
            },
        );
        $job = new ResultsImportJob(
            $bus,
            new ResultFileSettling(settleSeconds: 0, recheckSeconds: 3600),
            $factory,
            $this->createStub(Metrics::class),
            [$this->dir],
            lockTtl: 1,
            batchSize: 1,
        );

        try {
            $context = new SchedulerJobContext('resultsImport', new DateTimeImmutable(), null);
            $job->run($context);
            $job->run($context);

            self::assertSame([false, false, false], $takenByAnother);
        } finally {
            array_map(unlink(...), $files);
        }
    }

    private function tick(): void {
        $this->job->run(new SchedulerJobContext('resultsImport', new DateTimeImmutable(), null));
    }

    /**
     * The job with the real scan and import; only the job queue is replaced, so a queued import runs at once.
     */
    private function job(): ResultsImportJob {
        $scanner = App::getServiceByType(ResultsDirectoryScanner::class);
        $realBus = App::getServiceByType(CommandBus::class);
        $lockFactory = App::getServiceByType(LockFactory::class);
        self::assertInstanceOf(ResultsDirectoryScanner::class, $scanner);
        self::assertInstanceOf(CommandBus::class, $realBus);
        self::assertInstanceOf(LockFactory::class, $lockFactory);

        $bus = $this->createStub(CommandBus::class);
        $bus->method('dispatchAsync')->willReturnCallback(function (CommandInterface $command) use ($realBus): void {
            self::assertInstanceOf(ImportResultFileCommand::class, $command);
            $result = $realBus->dispatch($command);
            self::assertInstanceOf(ImportResultFileCommandResult::class, $result);
            $this->imports[] = $result;
        });
        $handler = new ScanResultsDirectoryCommandHandler($scanner, $bus);
        $bus->method('dispatch')->willReturnCallback(function (CommandInterface $command) use ($handler): ResultsScanResult {
            self::assertInstanceOf(ScanResultsDirectoryCommand::class, $command);
            // Only the folder of this test: a configured system may point at a real one.
            return $command->dir === $this->dir . '/'
                ? $handler->handle($command)
                : new ResultsScanResult(dir: $command->dir, seen: 0, queued: 0, unchanged: 0, invalid: 0);
        });

        return new ResultsImportJob(
            $bus,
            new ResultFileSettling(settleSeconds: 0, recheckSeconds: 3600),
            $lockFactory,
            $this->createStub(Metrics::class),
            [$this->dir],
        );
    }
}
