<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\Info;
use App\CQRS\CommandHandlers\ImportResultFileCommandHandler;
use App\CQRS\Commands\ImportResultFileCommand;
use App\DataObjects\Import\ResultFileImportStatus;
use App\GameModels\Factory\GameFactory;
use App\Models\GameGroup;
use App\Services\ResultFileImportStateRepository;
use App\Services\ResultFileVersionFactory;
use App\Services\ResultPrintService;
use App\Services\ResultsPrecacheService;
use DateTimeImmutable;
use Lsr\Db\DB;
use Lsr\Roadrunner\Tasks\TaskProducer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Redis;

/**
 * A result file names what was chosen when the game was loaded by its number: the music, the table, the tournament.
 * One that does not exist is left out, in every file a long-running process imports, not only in the first one.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`. The games and
 * the import state rows this test creates are removed again.
 */
final class UnknownIdImportTest extends TestCase
{
    /** Two games, imported one after the other. */
    private const array PLAYED = [
        __DIR__ . '/../Golden/games/evo5-0504006-0616_archive-3-team-tma.game',
        __DIR__ . '/../Golden/games/evo5-0504006-0615_archive-2-solo-dubstep.game',
    ];
    private const int UNKNOWN = 999999;

    private string $dir;
    private object $precache;
    private int $lastGameId;
    private int $lastGroupId;

    protected function setUp(): void {
        $dir = sys_get_temp_dir() . '/lac-unknown-id-' . uniqid('', true);
        mkdir($dir);
        $this->dir = (string) realpath($dir);
        Info::set('evo5-game-started', null);
        $this->lastGameId = (int) DB::select('evo5_games', 'MAX([id_game])')->fetchSingle(false);
        $this->lastGroupId = (int) DB::select(GameGroup::TABLE, 'MAX([id_group])')->fetchSingle(false);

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
        $container = App::getContainer();
        $container->removeService('resultPrecache');
        $container->addService('resultPrecache', $this->precache);
        foreach (DB::select('evo5_games', '[id_game]')->where('[id_game] > %i', $this->lastGameId)->fetchAll(cache: false) as $row) {
            GameFactory::getById((int) $row->id_game, ['system' => 'evo5'])?->delete();
        }
        DB::delete(GameGroup::TABLE, ['id_group > %i', $this->lastGroupId]);
        GameGroup::clearModelCache();
        foreach (glob($this->dir . '/*.game') ?: [] as $file) {
            DB::delete(ResultFileImportStateRepository::TABLE, ['path_hash = %s', sha1($file)]);
            unlink($file);
        }
        Info::set('evo5-game-started', null);
        rmdir($this->dir);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function references(): iterable {
        yield 'music' => ['music'];
        yield 'table' => ['table'];
        yield 'tournament' => ['tournament'];
    }

    #[Test]
    #[DataProvider('references')]
    public function every_file_that_names_something_unknown_is_imported_without_it(string $reference): void {
        foreach (self::PLAYED as $number => $played) {
            $this->import($number . '.game', self::content($played, $reference));
        }

        $games = DB::select('evo5_games', '[id_music], [id_table], [id_group]')
            ->where('[id_game] > %i', $this->lastGameId)
            ->fetchAll(cache: false);
        self::assertCount(2, $games);
        foreach ($games as $game) {
            self::assertSame([null, null, null], [$game->id_music, $game->id_table, $game->id_group]);
        }
    }

    /** The result file of a game loaded with this reference. */
    private static function content(string $played, string $reference): string {
        $content = (string) file_get_contents($played);
        self::assertSame(1, preg_match('/^TIMING\{[^,]+,[^,]+,[^,]+,\s*(\d+)/m', $content, $timing));
        $start = DateTimeImmutable::createFromFormat('YmdHis', $timing[1]);
        self::assertNotFalse($start);
        self::assertSame(1, preg_match('/^STYLE\{([^,]+),/m', $content, $style));
        $meta = json_encode(
            // The parser takes the meta of a game of this mode loaded shortly before it started.
            [$reference => self::UNKNOWN, 'hash' => 'x', 'mode' => $style[1], 'loadTime' => $start->getTimestamp() - 60],
            JSON_THROW_ON_ERROR,
        );
        $content = preg_replace(
            '/^GROUP\{[^}#]*\}#/m',
            'GROUP{,' . base64_encode((string) gzdeflate((string) gzdeflate($meta))) . '}#',
            $content,
            count: $replaced,
        );
        self::assertSame(1, $replaced);
        return (string) $content;
    }

    private function import(string $name, string $content): void {
        $file = $this->dir . '/' . $name;
        file_put_contents($file, $content);
        $version = new ResultFileVersionFactory()->fromFile($file);
        App::getServiceByType(ResultFileImportStateRepository::class)
            ?->saveSeen($version, 'evo5', ResultFileImportStatus::QUEUED, new DateTimeImmutable());

        $result = App::getContainer()->createInstance(ImportResultFileCommandHandler::class)->handle(
            new ImportResultFileCommand(
                path: $version->path,
                pathHash: $version->pathHash,
                system: 'evo5',
                mtime: $version->mtime,
                size: $version->size,
                contentHash: $version->contentHash,
                version: $version->version,
            ),
        );

        self::assertSame(ResultFileImportStatus::IMPORTED, $result->status, $name . ': ' . $result->error);
    }
}
