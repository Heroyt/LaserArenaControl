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
use App\Services\ResultContentRetention;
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
use Symfony\Component\Clock\MockClock;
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

    private const string SURVIVAL = __DIR__ . '/../Golden/games/evo6-0602022-fs-0115-04-t-survival-bm.game';

    private string $dir;
    private string $file;
    private object $precache;
    private ResultsImportJob $job;
    /** @var list<ImportResultFileCommandResult> */
    private array $imports = [];
    /** @var array<string, int> Highest game id of each system before the test */
    private array $lastGameIds = [];

    protected function setUp(): void {
        $this->dir = sys_get_temp_dir() . '/lac-results-job-' . uniqid('', true);
        mkdir($this->dir);
        $this->dir = (string) realpath($this->dir);
        $this->file = $this->dir . '/0615.game';
        Info::set('evo5-game-started', null);
        foreach (['evo5', 'evo6'] as $system) {
            $this->lastGameIds[$system] = (int) DB::select($system . '_games', 'MAX([id_game])')->fetchSingle(false);
        }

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
            if ($game !== null && $game->id > $this->lastGameIds[$game::SYSTEM]) {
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
    public function a_rewrite_with_a_pack_missing_does_not_replace_the_complete_game(): void {
        $content = (string) file_get_contents(self::PLAYED);
        $this->import($content);
        $code = $this->imports[0]->gameCode;
        self::assertNotNull($code);

        $this->import(self::withoutSecondPack($content));
        $this->tick();

        self::assertSame(
            [ResultFileImportStatus::IMPORTED, ResultFileImportStatus::SKIPPED],
            array_column($this->imports, 'status'),
        );
        self::assertSame('players-missing', $this->imports[1]->event);
        self::assertSame([2 => 3100, 3 => 2500], $this->storedScores($code));
        $state = App::getServiceByType(ResultFileImportStateRepository::class)?->findByPath($this->file);
        self::assertStringContainsString('vest(s) 3', (string) $state?->lastError);
    }

    #[Test]
    public function a_rewrite_with_a_pack_missing_and_other_shots_is_imported(): void {
        $content = (string) file_get_contents(self::PLAYED);
        $this->import($content);
        $code = $this->imports[0]->gameCode;
        self::assertNotNull($code);

        $this->import(str_replace('PACKX{2,3100,968,', 'PACKX{2,3100,969,', self::withoutSecondPack($content)));

        self::assertSame(ResultFileImportStatus::IMPORTED, $this->imports[1]->status);
        self::assertSame([2 => 3100, 3 => 0], $this->storedScores($code));
    }

    #[Test]
    public function a_rewrite_that_lost_a_pack_and_lowered_the_others_keeps_the_complete_game(): void {
        $content = self::survival();
        $this->import($content);
        $code = $this->imports[0]->gameCode;
        self::assertNotNull($code);
        $complete = $this->storedScores($code, 'evo6');

        $this->import(self::withoutVest($content, 4));

        self::assertSame('players-missing', $this->imports[1]->event);
        self::assertSame($complete, $this->storedScores($code, 'evo6'));
    }

    #[Test]
    public function a_second_lost_pack_keeps_the_game_imported_with_a_first_one_missing(): void {
        // The result parser stores the hits of such a file under shifted targets
        $short = self::withoutVest(self::survival(), 4);
        $this->import($short);
        $code = $this->imports[0]->gameCode;
        self::assertNotNull($code);
        $imported = $this->storedScores($code, 'evo6');

        $this->import(self::withoutVest($short, 8));

        self::assertSame('players-missing', $this->imports[1]->event);
        self::assertSame($imported, $this->storedScores($code, 'evo6'));
    }

    #[Test]
    public function shots_missing_in_both_versions_do_not_hold_the_new_one_back(): void {
        $content = (string) preg_replace('/^(PACKX\{1,-?\d+),\d+,/m', '$1,,', self::survival());
        $this->import($content);

        $this->import(self::withoutVest($content, 4));

        self::assertSame(ResultFileImportStatus::IMPORTED, $this->imports[1]->status);
    }

    #[Test]
    public function a_vest_listed_twice_in_the_imported_version_is_not_a_lost_vest(): void {
        $content = self::survival();
        $this->import((string) preg_replace('/^PACKX\{4,[^\r\n]*\R/m', '$0$0', $content));

        $this->import($content);

        self::assertSame(ResultFileImportStatus::IMPORTED, $this->imports[1]->status);
    }

    #[Test]
    public function a_preliminary_version_never_holds_back_the_final_one_that_lost_a_pack(): void {
        $content = self::survival();
        // Written from live counting: no shots for anybody
        $preliminary = preg_replace('/^(PACKX\{\d+,-?\d+),\d+,/m', '$1,0,', $content);
        self::assertIsString($preliminary);
        $this->import($preliminary);
        $code = $this->imports[0]->gameCode;
        self::assertNotNull($code);

        $this->import(self::withoutVest($content, 4));

        self::assertSame(ResultFileImportStatus::IMPORTED, $this->imports[1]->status);
        $scores = $this->storedScores($code, 'evo6');
        self::assertSame([8, 0], [count($scores), $scores[4]]);
    }

    /** The survival game without its load meta data, which names music the test database does not have. */
    private static function survival(): string {
        $content = preg_replace('/^GROUP\{[^\r\n]*#/m', 'GROUP{,,2}#', (string) file_get_contents(self::SURVIVAL));
        self::assertIsString($content);

        return $content;
    }

    /**
     * What the console writes after a download that lost one pack: its PACK row stays, its result rows and its column
     * of the hits are gone, and the others lose the score, hits, deaths and ranks they had with it.
     */
    private static function withoutVest(string $content, int $lost): string {
        preg_match_all('/^PACKX\{(\d+),[^,]*,[^,]*,[^,]*,[^,]*,(\d+),/m', $content, $packs);
        $vests = array_map(intval(...), $packs[1]);
        $column = array_search($lost, $vests, true);
        self::assertIsInt($column);
        $rank = (int) $packs[2][$column];
        preg_match_all('/^HITS\{(\d+),([^}]*)\}/m', $content, $rows);
        $matrix = [];
        foreach ($rows[1] as $i => $vest) {
            $matrix[(int) $vest] = array_map(intval(...), explode(',', $rows[2][$i]));
        }

        $lines = [];
        foreach (explode("\r\n", $content) as $line) {
            if (preg_match('/^(PACKX|PACKY|HITS)\{' . $lost . ',/', $line) === 1) {
                continue;
            }
            if (preg_match('/^HITS\{(.*)\}#$/', $line, $match) === 1) {
                $values = explode(',', $match[1]);
                array_splice($values, $column + 1, 1);
                $line = 'HITS{' . implode(',', $values) . '}#';
            } elseif (preg_match('/^PACKX\{(.*)\}#$/', $line, $match) === 1) {
                $values = explode(',', $match[1]);
                $vest = (int) $values[0];
                $onLost = $matrix[$vest][$column];
                $values[1] = (string) ((int) $values[1] - 50 * $onLost);
                $values[3] = (string) ((int) $values[3] - $onLost);
                $values[4] = (string) ((int) $values[4] - $matrix[$lost][array_search($vest, $vests, true)]);
                $values[5] = (string) ((int) $values[5] - ((int) $values[5] > $rank ? 1 : 0));
                $line = 'PACKX{' . implode(',', $values) . '}#';
            } elseif (str_starts_with($line, 'GAME{')) {
                $line = (string) preg_replace('/,' . count($vests) . '\}#$/', ',' . (count($vests) - 1) . '}#', $line);
            }
            $lines[] = $line;
        }

        return implode("\r\n", $lines);
    }

    #[Test]
    public function a_forced_import_applies_a_rewrite_with_a_pack_missing(): void {
        $content = (string) file_get_contents(self::PLAYED);
        $this->import($content);
        $code = $this->imports[0]->gameCode;
        self::assertNotNull($code);
        $short = self::withoutSecondPack($content);
        $this->import($short);

        $scanner = App::getServiceByType(ResultsDirectoryScanner::class);
        $bus = App::getServiceByType(CommandBus::class);
        self::assertNotNull($scanner);
        self::assertNotNull($bus);
        $queued = $scanner->scanFile($this->file, true)->queuedFiles[0];
        $result = $bus->dispatch(ImportResultFileCommand::fromQueuedFile($queued, force: true));

        self::assertSame(ResultFileImportStatus::IMPORTED, $result->status);
        self::assertSame([2 => 3100, 3 => 0], $this->storedScores($code));
    }

    /** @return array<int, int> Score of the stored players by vest, read from the database */
    private function storedScores(string $code, string $system = 'evo5'): array {
        $scores = [];
        $rows = DB::select($system . '_players', '[vest], [score]')
            ->where('[id_game] = (SELECT [id_game] FROM %n WHERE [code] = %s)', $system . '_games', $code)
            ->orderBy('vest')
            ->fetchAll(cache: false);
        foreach ($rows as $row) {
            $scores[(int) $row->vest] = (int) $row->score;
        }

        return $scores;
    }

    /** The console may write the file again; the scan imports it once it stops changing. */
    private function import(string $content): void {
        file_put_contents($this->file, $content);
        touch($this->file, time() - 30);
        $this->tick();
        $this->tick();
    }

    /**
     * What the console writes after a second download that lost one pack: its PACK row stays, its result rows and its
     * row and column of the hits are gone, and the game counts one player less.
     */
    private static function withoutSecondPack(string $content): string {
        $short = preg_replace(
            ['/^(PACKX|PACKY|HITS)\{3,[^\r\n]*\R/m', '/^(HITS\{2,0),58\}/m', '/^(GAME\{[^}]*),2\}/m'],
            ['', '$1}', '$1,1}'],
            $content,
        );
        self::assertIsString($short);
        self::assertStringNotContainsString('PACKX{3,', $short);
        self::assertStringContainsString('HITS{2,0}#', $short);
        self::assertStringContainsString('PACK{3,', $short);

        return $short;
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
            $this->createStub(ResultsDirectoryScanner::class),
            $this->createStub(ResultContentRetention::class),
            new MockClock(),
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
            $scanner,
            $this->createStub(ResultContentRetention::class),
            new MockClock(),
            $lockFactory,
            $this->createStub(Metrics::class),
            [$this->dir],
        );
    }
}
