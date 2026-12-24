<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Info;
use App\Install\DbInstall;
use App\Install\DropLegacyGroupKey;
use App\Install\Install;
use Lsr\Caching\Cache;
use Lsr\Core\App;
use Lsr\Db\Connection;
use Lsr\Db\DB;
use Lsr\Serializer\Mapper;
use Nette\Caching\Storages\MemoryStorage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\DisposableDatabase;

/**
 * The installer runs on every start of an arena, so a repeated run must not change the schema. It cached the "no such
 * foreign key" answer of the run that created a key and added the key again on every later run.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`. The tests change
 * the schema, so they run only on a test database ({@see DisposableDatabase}).
 */
final class DbInstallRepeatTest extends TestCase
{
    use DisposableDatabase;

    private Connection $connection;

    protected function setUp(): void {
        // The test bootstrap caches nothing; an arena does, and the bug needs a cache that keeps the answer.
        $this->connection = DB::getConnection();
        $mapper = App::getServiceByType(Mapper::class);
        self::assertInstanceOf(Mapper::class, $mapper);
        $config = App::getContainer()->getParameters()['db'];
        DB::init(new Connection(new Cache(new MemoryStorage()), $mapper, $config));
        $this->requireDisposableDatabase();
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

    #[Test]
    public function timelines_of_an_older_installation_are_keyed_by_the_game_code(): void {
        $this->requireDisposableDatabase('game_events', 'game_timelines');
        // Back to what lg-domain alpha.4 installed, with keys under names of their own, and no applied version
        foreach (['game_events', 'game_timelines'] as $table) {
            DB::query('DROP TABLE %n', $table);
        }
        DB::query("CREATE TABLE [game_events] ([game_id] int unsigned NOT NULL, [seq] int unsigned NOT NULL, [t_ms] int NOT NULL, [type] varchar(16) NOT NULL, [vest] smallint unsigned NULL, [target_vest] smallint unsigned NULL, [value] int NULL, [data] JSON NULL, PRIMARY KEY ([game_id], [seq]), CONSTRAINT [events_of_game] FOREIGN KEY ([game_id]) REFERENCES [games] ([id]) ON DELETE CASCADE)");
        DB::query('CREATE TABLE [game_timelines] ([game_id] int unsigned NOT NULL, [hits_observed] int unsigned NOT NULL, [hits_matched] int unsigned NOT NULL, [hits_expected] int unsigned NOT NULL, PRIMARY KEY ([game_id]), CONSTRAINT [timeline_of_game] FOREIGN KEY ([game_id]) REFERENCES [games] ([id]) ON DELETE CASCADE)');
        $versions = (array) Info::get('db_version', []);
        unset($versions['game_events'], $versions['game_timelines']);
        Info::set('db_version', $versions);

        self::assertTrue(Install::install());
        self::assertTrue(Install::install());

        foreach (['game_events', 'game_timelines'] as $table) {
            $columns = DB::query('SHOW COLUMNS FROM %n', $table)->fetchPairs('Field', 'Field');
            self::assertArrayHasKey('game_code', $columns, $table);
            self::assertArrayNotHasKey('game_id', $columns, $table);
            self::assertSame([], $this->keys('game_id', $table));
        }
    }

    #[Test]
    public function an_installation_of_lg_domain_alpha1_gets_the_roster_link_of_alpha2(): void {
        $this->requireDisposableDatabase('group_payments', 'session_group_reservations', 'roster_members', 'session_groups', 'rosters');
        // Back to what alpha.1 installed: no roster tables, no roster link, no applied version of `game_players`.
        foreach ($this->keys('roster_member_id', 'game_players') as $name) {
            DB::query('ALTER TABLE [game_players] DROP FOREIGN KEY %n', $name);
        }
        DB::query('ALTER TABLE [game_players] DROP INDEX IF EXISTS [roster_member_id], DROP COLUMN [roster_member_id]');
        foreach (['group_payments', 'session_group_reservations', 'roster_members', 'session_groups', 'rosters'] as $table) {
            DB::query('DROP TABLE %n', $table);
        }
        $versions = (array) Info::get('db_version', []);
        unset($versions['game_players']);
        Info::set('db_version', $versions);
        DB::insert('games', ['code' => 'upgrade-alpha1', 'system' => 'evo5', 'start' => '2026-12-01 10:00:00']);
        $game = DB::getInsertId();
        DB::insert('game_players', ['game_id' => $game, 'system' => 'evo5', 'vest' => 1, 'name' => 'Kept']);

        try {
            self::assertTrue(DbInstall::install());
            self::assertTrue(DbInstall::install());

            self::assertCount(1, $this->keys('roster_member_id', 'game_players'));
            $player = DB::query('SELECT [name], [roster_member_id] FROM [game_players] WHERE [game_id] = %i', $game)->fetch(false);
            self::assertNotNull($player);
            self::assertSame('Kept', $player->name);
            self::assertNull($player->roster_member_id);
        } finally {
            DB::delete('games', ['[id] = %i', $game]);
        }
    }

    /** @return list<string> The foreign keys of `games.music_id` */
    private function musicKeys(): array {
        return $this->keys('music_id');
    }

    /** @return list<string> The foreign keys of a column */
    private function keys(string $column, string $table = 'games'): array {
        $keys = [];
        $rows = DB::query(
            'SELECT [CONSTRAINT_NAME] AS [name] FROM [INFORMATION_SCHEMA.KEY_COLUMN_USAGE]
             WHERE [TABLE_SCHEMA] = DATABASE() AND [TABLE_NAME] = %s AND [COLUMN_NAME] = %s AND [REFERENCED_TABLE_NAME] IS NOT NULL',
            $table,
            $column,
        )->fetchAll();
        foreach ($rows as $row) {
            $keys[] = (string) $row->name;
        }

        return $keys;
    }
}
