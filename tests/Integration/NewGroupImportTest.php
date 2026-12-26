<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\Info;
use App\CQRS\CommandHandlers\ImportResultFileCommandHandler;
use App\CQRS\Commands\ImportResultFileCommand;
use App\DataObjects\Import\ResultFileImportStatus;
use App\Game\Application\DomainImportShadow;
use App\GameModels\Factory\GameFactory;
use App\Models\GameGroup;
use App\Models\Group\PlayerPayInfoDto;
use App\Models\PriceGroup;
use App\Services\ResultFileImporter;
use App\Services\ResultFileImportStateRepository;
use App\Services\ResultFileVersionFactory;
use App\Services\ResultPrintService;
use App\Services\ResultsPrecacheService;
use DateTimeImmutable;
use Dibi\Connection;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use Lsr\Roadrunner\Tasks\TaskProducer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Redis;
use RuntimeException;
use Tests\Support\InProcessClient;

/**
 * A result file that asks for a new group: the first import creates the group and links the game, every further import
 * of the game keeps it, also a retry after a failure and an import running at the same time.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`. The games, the
 * groups and the import state rows this test creates are removed again.
 */
final class NewGroupImportTest extends TestCase
{
    /** Five players of two teams. */
    private const string PLAYED = __DIR__ . '/../Golden/games/evo5-0504006-0616_archive-3-team-tma.game';

    private string $file;
    private object $precache;
    private int $lastGameId;
    private int $lastGroupId;

    protected function setUp(): void {
        $dir = sys_get_temp_dir() . '/lac-new-group-' . uniqid('', true);
        mkdir($dir);
        $this->file = (string) realpath($dir) . '/0616.game';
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
        DB::delete(ResultFileImportStateRepository::TABLE, ['path_hash = %s', sha1($this->file)]);
        Info::set('evo5-game-started', null);
        @unlink($this->file);
        rmdir(dirname($this->file));
    }

    /**
     * @return iterable<string, array{string|int}>
     */
    public static function newGroups(): iterable {
        yield 'the option "new group"' => ['new'];
        yield 'a group deleted since the game was loaded' => [999999];
    }

    #[Test]
    #[DataProvider('newGroups')]
    public function every_import_of_a_game_keeps_the_group_the_first_one_created(string|int $asked): void {
        $content = self::content($asked);

        // The console writes the file again and again: every version is imported.
        $groups = [];
        foreach (['', "\n", "\n\n"] as $rewrite) {
            $this->import($content . $rewrite);
            $groups[] = $this->gameGroup();
        }

        $created = $this->createdGroups();
        self::assertCount(1, $created);
        self::assertSame([$created[0], $created[0], $created[0]], $groups);
        // As another request sees it, without the models of the imports.
        ModelRepository::clearInstances();
        self::assertCount(5, GameGroup::get($created[0])->players);

        // Somebody moves the game to another group, or takes it out of any: a further import leaves it so.
        $other = new GameGroup();
        $other->name = 'Picked by hand';
        self::assertTrue($other->save());
        foreach ([$other->id, null] as $picked) {
            DB::update('evo5_games', ['id_group' => $picked], ['id_game > %i', $this->lastGameId]);
            $this->import($content . str_repeat("\n", $picked === null ? 4 : 3));
            self::assertSame($picked, $this->gameGroup());
        }
        self::assertSame([$created[0], $other->id], $this->createdGroups());
    }

    #[Test]
    public function the_printed_list_names_a_deleted_price_category_a_player_still_has(): void {
        $this->import(self::content('new'));
        ModelRepository::clearInstances();
        $group = GameGroup::get((int) $this->gameGroup());
        $player = array_values($group->players)[0];
        DB::insert(PriceGroup::TABLE, ['name' => 'Cheaper last year', 'price' => 5_000, 'deleted' => 1]);
        $price = DB::getInsertId();
        DB::insert(PriceGroup::TABLE, ['name' => 'Adult', 'price' => 12_000, 'deleted' => 0]);
        $active = DB::getInsertId();
        PriceGroup::clearModelCache();

        try {
            $group->setMeta(['payment' => [$player->asciiName => new PlayerPayInfoDto($player->name, 1, 1, $price)]]);
            self::assertTrue($group->save());

            $response = InProcessClient::send('GET', '/gameGroups/' . $group->id . '/print', headers: ['Accept' => 'text/html']);

            self::assertSame(200, $response->getStatusCode());
            self::assertStringContainsString('Cheaper last year', (string) $response->getBody());
        } finally {
            DB::delete(PriceGroup::TABLE, ['[id_price] IN %in', [$price, $active]]);
            PriceGroup::clearModelCache();
        }
    }

    #[Test]
    public function a_retry_after_a_failure_keeps_the_group(): void {
        $content = self::content('new');
        $failing = $this->createStub(DomainImportShadow::class);
        $failing->method('run')->willThrowException(new RuntimeException('It broke after the save.'));
        $importer = App::getContainer()->createInstance(ResultFileImporter::class, ['domainImport' => $failing]);
        $this->import($content, ResultFileImportStatus::FAILED, $importer);
        $first = $this->gameGroup();

        $this->import($content);

        self::assertSame([$first], $this->createdGroups());
        self::assertSame($first, $this->gameGroup());
    }

    #[Test]
    public function two_imports_of_a_game_at_once_make_one_group(): void {
        $content = self::content('new');
        // The other import: its group and its game are written, not committed yet.
        $connection = DB::getConnection()->connection;
        $other = new Connection($connection->getConfig());
        $other->begin();
        $other->query('INSERT INTO %n %v', GameGroup::TABLE, ['name' => 'The other import', 'active' => 1]);
        $group = $other->getInsertId();
        $other->query('INSERT INTO %n %v', 'evo5_games', [
            'code'     => 'g-other-import',
            'start'    => self::start(),
            'id_group' => $group,
        ]);

        try {
            // This import sees neither, and waits for the other one on the start of the game until it gives up.
            DB::getConnection()->query('SET SESSION innodb_lock_wait_timeout = 1');
            $this->import($content, ResultFileImportStatus::FAILED);
            $other->commit();
        } finally {
            DB::getConnection()->query('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            $other->disconnect();
        }
        self::assertSame([$group], $this->createdGroups(), 'the failed import left no group');

        $this->import($content);

        self::assertSame([$group], $this->createdGroups());
        self::assertSame($group, $this->gameGroup());
    }

    private static function start(): DateTimeImmutable {
        preg_match('/^TIMING\{[^,]+,[^,]+,[^,]+,\s*(\d+)/m', (string) file_get_contents(self::PLAYED), $match);
        $start = DateTimeImmutable::createFromFormat('YmdHis', $match[1] ?? '');
        self::assertNotFalse($start);
        return $start;
    }

    /** The result file of a game loaded with this group. */
    private static function content(string|int $group): string {
        $meta = json_encode(
            // The parser takes the meta of a game of this mode loaded shortly before it started.
            ['group' => $group, 'hash' => 'x', 'mode' => '3-TEAM-TMA', 'loadTime' => self::start()->getTimestamp() - 60],
            JSON_THROW_ON_ERROR,
        );
        $content = preg_replace(
            '/^GROUP\{[^}#]*\}#/m',
            'GROUP{,' . base64_encode((string) gzdeflate((string) gzdeflate($meta))) . '}#',
            (string) file_get_contents(self::PLAYED),
        );
        self::assertIsString($content);
        return $content;
    }

    private function import(
        string                 $content,
        ResultFileImportStatus $expected = ResultFileImportStatus::IMPORTED,
        ?ResultFileImporter    $importer = null,
    ): void {
        file_put_contents($this->file, $content);
        $version = new ResultFileVersionFactory()->fromFile($this->file);
        App::getServiceByType(ResultFileImportStateRepository::class)
            ?->saveSeen($version, 'evo5', ResultFileImportStatus::QUEUED, new DateTimeImmutable());
        $handler = App::getContainer()->createInstance(
            ImportResultFileCommandHandler::class,
            $importer === null ? [] : ['importer' => $importer],
        );

        $result = $handler->handle(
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

        self::assertSame($expected, $result->status, (string) $result->error);
    }

    /** The group of the only game this test imported. */
    private function gameGroup(): ?int {
        $rows = DB::select('evo5_games', '[id_group]')->where('[id_game] > %i', $this->lastGameId)->fetchAll(cache: false);
        self::assertCount(1, $rows);
        return $rows[0]->id_group;
    }

    /** @return list<int> Groups created since the test started */
    private function createdGroups(): array {
        return array_values(
            DB::select(GameGroup::TABLE, '[id_group]')
                ->where('[id_group] > %i', $this->lastGroupId)
                ->orderBy('id_group')
                ->fetchPairs(value: 'id_group', cache: false),
        );
    }
}
