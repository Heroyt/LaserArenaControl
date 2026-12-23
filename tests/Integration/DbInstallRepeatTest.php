<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Install\DbInstall;
use App\Install\DropLegacyGroupKey;
use Lsr\Caching\Cache;
use Lsr\Core\App;
use Lsr\Db\Connection;
use Lsr\Db\DB;
use Lsr\Serializer\Mapper;
use Nette\Caching\Storages\MemoryStorage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The installer runs on every start of an arena, so a repeated run must not change the schema. It cached the "no such
 * foreign key" answer of the run that created a key and added the key again on every later run.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`.
 */
final class DbInstallRepeatTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void {
        // The test bootstrap caches nothing; an arena does, and the bug needs a cache that keeps the answer.
        $this->connection = DB::getConnection();
        $mapper = App::getServiceByType(Mapper::class);
        self::assertInstanceOf(Mapper::class, $mapper);
        $config = App::getContainer()->getParameters()['db'];
        DB::init(new Connection(new Cache(new MemoryStorage()), $mapper, $config));
    }

    protected function tearDown(): void {
        DB::init($this->connection);
    }

    #[Test]
    public function a_repeated_install_adds_a_missing_foreign_key_once(): void {
        foreach ($this->musicKeys() as $name) {
            DB::query('ALTER TABLE [games] DROP FOREIGN KEY %n', $name);
        }
        self::assertSame([], $this->musicKeys());

        self::assertTrue(DbInstall::install());
        self::assertTrue(DbInstall::install());

        self::assertCount(1, $this->musicKeys());
    }

    #[Test]
    public function the_group_key_of_an_older_installation_is_dropped_and_stays_dropped(): void {
        if ($this->keys('group_id') === []) {
            DB::query('ALTER TABLE [games] ADD FOREIGN KEY ([group_id]) REFERENCES [game_groups] ([id_group]) ON DELETE SET NULL');
        }
        self::assertCount(1, $this->keys('group_id'));

        self::assertTrue(DbInstall::install());
        self::assertTrue(DropLegacyGroupKey::install());
        self::assertTrue(DropLegacyGroupKey::install());
        self::assertTrue(DbInstall::install());

        self::assertSame([], $this->keys('group_id'));
    }

    /** @return list<string> The foreign keys of `games.music_id` */
    private function musicKeys(): array {
        return $this->keys('music_id');
    }

    /** @return list<string> The foreign keys of a column of `games` */
    private function keys(string $column): array {
        $keys = [];
        $rows = DB::query(
            'SELECT [CONSTRAINT_NAME] AS [name] FROM [INFORMATION_SCHEMA.KEY_COLUMN_USAGE]
             WHERE [TABLE_SCHEMA] = DATABASE() AND [TABLE_NAME] = %s AND [COLUMN_NAME] = %s AND [REFERENCED_TABLE_NAME] IS NOT NULL',
            'games',
            $column,
        )->fetchAll();
        foreach ($rows as $row) {
            $keys[] = (string) $row->name;
        }

        return $keys;
    }
}
