<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Arena\Tables\Models\Table;
use App\Competition\Models\Game;
use App\Competition\Models\GameTeam;
use App\Competition\Models\Group;
use App\Competition\Models\League;
use App\Competition\Models\MultiProgression;
use App\Competition\Models\Player;
use App\Competition\Models\Progression;
use App\Competition\Models\Team;
use App\Competition\Models\Tournament;
use App\Install\DbInstall;
use Lsr\Core\Migrations\MigrationLoader;
use Lsr\Orm\Model;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DbInstallTest extends TestCase
{
    /** @return iterable<string, array{string, string|int, bool}> */
    public static function versions(): iterable {
        yield 'the version the table already has' => ['0.1.0', '0.1.0', false];
        yield 'an older version' => ['0.2', '0.1', false];
        yield 'a newer version' => ['0.1', '0.2', true];
        yield 'a fresh table' => ['0.0', '0.1.0', true];
        yield 'always' => ['9.9', 'always', true];
        yield 'an integer NEON key, applied' => ['1', 1, false];
        yield 'an integer NEON key, pending' => ['0.0', 1, true];
    }

    #[Test]
    #[DataProvider('versions')]
    public function a_modification_runs_only_while_the_table_version_is_lower(string $current, string|int $version, bool $pending): void {
        self::assertSame($pending, DbInstall::isModificationPending($current, $version));
    }

    #[Test]
    public function a_version_recorded_under_a_pre_fold_class_name_moves_to_the_table_name(): void {
        $versions = DbInstall::renameVersionKeys([
            'LAC\\Modules\\Tournament\\Models\\Tournament' => '0.3',
            'LAC\\Modules\\Tables\\Models\\Table' => '0.1',
            'evo5_games' => '0.2',
        ]);

        ksort($versions);
        self::assertSame(['evo5_games' => '0.2', Table::TABLE => '0.1', Tournament::TABLE => '0.3'], $versions);
    }

    #[Test]
    public function a_stale_class_key_never_lowers_the_version_of_the_table(): void {
        $versions = DbInstall::renameVersionKeys([
            'LAC\\Modules\\Tournament\\Models\\Tournament' => '0.1',
            Tournament::TABLE => '0.3',
        ]);

        self::assertSame([Tournament::TABLE => '0.3'], $versions);
    }

    #[Test]
    public function versions_keyed_by_table_name_are_left_alone(): void {
        $versions = [Tournament::TABLE => '0.3', Table::TABLE => '0.0', 'page_info' => '1.2'];

        self::assertSame($versions, DbInstall::renameVersionKeys($versions));
    }

    #[Test]
    public function an_installation_with_pre_fold_class_keys_applies_no_tournament_modification_again(): void {
        $migrations = MigrationLoader::transformToDto(self::loadMigrations());
        $migration = $migrations[Tournament::class] ?? null;
        self::assertNotNull($migration);
        self::assertSame(['0.1', '0.2', '0.3'], array_map('strval', array_keys($migration->modifications)));

        $versions = DbInstall::renameVersionKeys(['LAC\\Modules\\Tournament\\Models\\Tournament' => '0.3']);
        $applied = $versions[Tournament::TABLE] ?? '0.0';

        foreach (array_keys($migration->modifications) as $version) {
            self::assertFalse(DbInstall::isModificationPending($applied, $version), 'Version ' . $version);
        }
    }

    #[Test]
    public function every_class_keyed_migration_is_a_loadable_model(): void {
        $migrations = self::loadMigrations();

        $missing = [];
        foreach (array_keys($migrations) as $key) {
            if (str_contains((string) $key, '\\') && ! is_subclass_of($key, Model::class)) {
                $missing[] = $key;
            }
        }

        self::assertSame([], $missing, 'Migration keys naming a class that is not a Model are treated as table names.');
        self::assertArrayHasKey(Tournament::class, $migrations);
        self::assertArrayHasKey(Table::class, $migrations);
    }

    #[Test]
    public function every_renamed_key_points_to_a_migration_of_the_current_class(): void {
        $migrations = self::loadMigrations();

        foreach (DbInstall::RENAMED_MIGRATION_KEYS as $oldKey => $class) {
            self::assertFalse(class_exists($oldKey), $oldKey . ' still exists');
            self::assertArrayHasKey($class, $migrations);
        }
    }

    /**
     * The installer drops every non-primary index that is neither declared in `indexes` nor named after a foreign-key
     * column, on every run (also on a fresh install), so an index written only into the inline definition is lost.
     */
    #[Test]
    public function every_index_of_a_table_definition_is_declared_so_the_installer_keeps_it(): void {
        $dropped = [];
        foreach (self::loadMigrations() as $table => $migration) {
            if ( ! str_starts_with($table, 'App\\Competition\\') && ! str_starts_with($table, 'App\\Arena\\Tables\\') && ! str_starts_with($table, 'tournament_')) {
                continue; // Only the competition and tables migrations are covered here.
            }
            $definition = (string) ($migration['definition'] ?? '');
            if ($definition === '' || ! preg_match_all('/^\s*(?:UNIQUE\s+)?KEY\s+`([^`]+)`/mi', $definition, $matches)) {
                continue;
            }

            $kept = [];
            foreach ($migration['indexes'] ?? [] as $index) {
                $kept[] = $index['name'];
            }
            foreach ($migration['foreignKeys'] ?? [] as $foreignKey) {
                $kept[] = $foreignKey['column'];
            }

            foreach (array_diff($matches[1], $kept) as $name) {
                $dropped[] = $table . '.' . $name;
            }
        }

        self::assertSame([], $dropped, 'Indexes the installer drops again: declare them under `indexes`.');
    }

    /** The ORM selects the primary-key column of the model: a table without it cannot be loaded at all. */
    #[Test]
    #[DataProvider('competitionModels')]
    public function a_competition_table_has_the_primary_key_of_its_model(string $model): void {
        $migrations = self::loadMigrations();
        $migration = $migrations[$model] ?? $migrations[$model::TABLE] ?? null;

        self::assertNotNull($migration, 'No migration of ' . $model);
        self::assertStringContainsString(
            'PRIMARY KEY (`' . $model::getPrimaryKey() . '`)',
            (string) $migration['definition'],
        );
    }

    /** @return iterable<string, array{class-string<Model>}> */
    public static function competitionModels(): iterable {
        foreach ([League::class, Tournament::class, Group::class, Team::class, Player::class, Game::class, GameTeam::class, Progression::class, MultiProgression::class] as $model) {
            yield $model => [$model];
        }
    }

    /** @return array<string, array<mixed>> The application's migrations, as DbInstall::install() loads them. */
    private static function loadMigrations(): array {
        $cwd = getcwd();
        chdir(ROOT);
        try {
            $loader = new MigrationLoader(ROOT . 'config/migrations.neon');
            $loader->load();
        } finally {
            chdir($cwd);
        }
        return $loader->migrations;
    }
}
