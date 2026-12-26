<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Arena\Tables\Services\TableGameLinks;
use App\Cli\Commands\Games\MigrateGamesCommand;
use App\Core\Info;
use App\Game\Application\GameMigration;
use App\Game\Application\GameMigrationOptions;
use App\Game\Infrastructure\DibiModeCatalogue;
use App\Game\Infrastructure\DibiModeNumbers;
use App\Game\Infrastructure\LegacyModeMappingFile;
use App\Game\Infrastructure\MigrationLock;
use App\Game\Infrastructure\MigrationLockLost;
use App\Game\Infrastructure\ReadOnlyRun;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\Game;
use App\GameModels\Tools\Lasermaxx\RegressionStatCalculator;
use App\Services\GameSaver;
use DateTimeImmutable;
use Dibi\Event;
use Lsr\Caching\Cache;
use Lsr\Core\App;
use Lsr\Db\Connection;
use Lsr\Db\DB;
use Lsr\Lg\Results\AbstractResultsParser;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\LgDomain\Db\DibiGameRepository;
use Lsr\LgDomain\Db\DibiGameSnapshots;
use Lsr\LgDomain\Db\Migration\DibiGameWriter;
use Lsr\LgDomain\Db\Migration\DibiLegacyIdMap;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\LegacyEntity;
use Lsr\LgDomain\Mode\GameMode;
use Lsr\Orm\ModelRepository;
use Lsr\Serializer\Mapper;
use Nette\Caching\Cache as NetteCache;
use Nette\Caching\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Redis;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\DisposableDatabase;
use Throwable;

/**
 * `games:migrate` on golden result files stored by today's import. Needs the database installed (`bin/console
 * install`) and Redis; run with `composer test:integration`. The runs that must only read have a connection of their
 * own, so the data is committed: the tests run on a `_test` database only and remove what they stored.
 */
final class MigrateGamesCommandTest extends TestCase
{
    use DisposableDatabase;

    private const string FIXTURES = __DIR__ . '/../Golden/games/';

    private const array GAMES = [
        'evo5' => 'evo5-0504006-0615_archive-2-solo-dubstep.game',
        'evo6' => 'evo6-0602022-fs-0115-04-t-survival-bm.game',
    ];

    private const string TEAM_GAME = 'evo5-0504010-0030_archive-1-team-deathmach.game';

    /** Exit code of a run that did not finish */
    private const int ABORTED = 2;

    private string $mapping = '';

    protected function setUp(): void {
        $this->requireDisposableDatabase();
        $this->clean();
        foreach (self::GAMES as $system => $file) {
            $this->store($system, $file);
        }
        $this->mapping = (string) tempnam(sys_get_temp_dir(), 'mapping');
        file_put_contents($this->mapping, '{"byTitle": {"a title no game has": ["migration-test", null]}}');
    }

    protected function tearDown(): void {
        if ($this->mapping !== '') {
            unlink($this->mapping);
            $this->clean();
        }
    }

    #[Test]
    public function a_run_without_write_stores_nothing_and_writing_and_verifying_need_the_mapping(): void {
        $dry = $this->run_([]);
        self::assertSame(Command::SUCCESS, $dry->getStatusCode(), $dry->getDisplay());
        self::assertStringContainsString('evo5 new games: read 1, inserted 1', $dry->getDisplay());

        self::assertSame(Command::INVALID, $this->run_(['--write' => true])->getStatusCode());
        self::assertSame(Command::INVALID, $this->run_(['--verify' => true])->getStatusCode());

        self::assertSame(0, $this->count_('games'));
        self::assertSame(0, $this->count_('game_legacy_ids'));
    }

    #[Test]
    public function migrated_games_verify_and_a_repeated_run_adds_nothing(): void {
        $options = ['--write' => true, '--mode-mapping' => $this->mapping, '--batch' => '1'];
        $first = $this->run_($options);
        self::assertSame(Command::SUCCESS, $first->getStatusCode(), $first->getDisplay());
        self::assertSame(2, $this->count_('games'));
        self::assertSame($this->count_('evo5_players') + $this->count_('evo6_players'), $this->count_('game_players'));
        $hits = $this->count_('game_hits');
        self::assertSame($this->count_('evo5_hits') + $this->count_('evo6_hits'), $hits);

        $verify = $this->run_(['--verify' => true, '--mode-mapping' => $this->mapping]);
        self::assertSame(Command::SUCCESS, $verify->getStatusCode(), $verify->getDisplay());

        $again = $this->run_($options);
        self::assertStringContainsString('evo5 new games: read 0, inserted 0', $again->getDisplay());
        $refresh = $this->run_($options + ['--refresh' => true]);
        self::assertStringContainsString('evo6 refresh games: read 1, inserted 0, updated 1', $refresh->getDisplay());
        self::assertSame([2, $hits], [$this->count_('games'), $this->count_('game_hits')]);
    }

    #[Test]
    public function verify_lists_the_tournament_matches_whose_game_is_not_stored(): void {
        $this->run_(['--write' => true, '--mode-mapping' => $this->mapping]);
        DB::insert('tournaments', ['name' => 'Verify test', 'start' => new DateTimeImmutable('2026-12-01 10:00:00')]);
        $tournament = DB::getInsertId();
        try {
            $code = (string) DB::query('SELECT [code] FROM [games] LIMIT 1')->fetchSingle();
            DB::insert('tournament_games', ['id_tournament' => $tournament, 'code' => $code]);
            DB::insert('tournament_games', ['id_tournament' => $tournament, 'code' => 'g-no-game']);
            $gone = DB::getInsertId();
            DB::insert('tournament_games', ['id_tournament' => $tournament, 'code' => null]);

            $verify = $this->run_(['--verify' => true, '--mode-mapping' => $this->mapping]);

            self::assertSame(Command::SUCCESS, $verify->getStatusCode(), $verify->getDisplay());
            self::assertStringContainsString('tournament matches whose game is not stored: 1', $verify->getDisplay());
            self::assertStringContainsString('matches: ' . $gone . "\n", $verify->getDisplay());
        } finally {
            DB::delete('tournaments', ['[id_tournament] = %i', $tournament]);
        }
    }

    #[Test]
    public function the_legacy_mode_number_is_kept_verified_and_read_again_by_a_refresh(): void {
        $options = ['--write' => true, '--mode-mapping' => $this->mapping, '--system' => 'evo5'];
        $legacy = DB::query('SELECT [id_game], [id_mode] FROM [evo5_games]')->fetch(false);
        self::assertNotNull($legacy?->id_mode);
        $this->run_($options);
        self::assertSame([(int) $legacy->id_game => (int) $legacy->id_mode], $this->modeNumbers());

        // Another mode in the legacy table: a repeated run leaves the stored number, the verification names it
        $other = (int) DB::query('SELECT MIN([id_mode]) FROM [game_modes] WHERE [id_mode] <> %i', $legacy->id_mode)->fetchSingle();
        DB::update('evo5_games', ['id_mode' => $other], ['[id_game] = %i', $legacy->id_game]);
        $this->run_($options);
        $verify = $this->run_(['--verify' => true, '--mode-mapping' => $this->mapping, '--system' => 'evo5']);
        self::assertSame(Command::FAILURE, $verify->getStatusCode(), $verify->getDisplay());
        self::assertStringContainsString('mode numbers differ: evo5 ' . $legacy->id_game, $verify->getDisplay());

        $this->run_($options + ['--refresh' => true]);
        self::assertSame([(int) $legacy->id_game => $other], $this->modeNumbers());

        DB::update('evo5_games', ['id_mode' => null], ['[id_game] = %i', $legacy->id_game]);
        $this->run_($options + ['--refresh' => true]);
        self::assertSame([], $this->modeNumbers());
    }

    #[Test]
    public function a_refresh_that_stops_keeps_the_mode_numbers_of_the_games_it_did_not_reach(): void {
        $this->store('evo5', self::TEAM_GAME);
        $this->run_(['--write' => true, '--mode-mapping' => $this->mapping, '--system' => 'evo5']);
        $before = $this->modeNumbers();
        self::assertCount(2, $before);
        [$first, $second] = array_keys($before);
        $other = (int) DB::query('SELECT MIN([id_mode]) FROM [game_modes] WHERE [id_mode] NOT IN %in', array_values($before))->fetchSingle();
        DB::update('evo5_games', ['id_mode' => $other], ['1 = 1']);

        $migration = App::getServiceByType(GameMigration::class);
        self::assertNotNull($migration);
        try {
            $migration->refresh($migration->source(System::Evo5), $this->stoppingAfterTheFirstBatch(), [$first, $second]);
            self::fail('The run was to stop.');
        } catch (Throwable $e) {
            self::assertStringContainsString('Taken over.', $e->getMessage());
        }

        self::assertEquals([$first => $other, $second => $before[$second]], $this->modeNumbers());
    }

    #[Test]
    public function a_run_that_stops_after_a_batch_has_cleaned_the_cached_counts(): void {
        $this->store('evo5', self::TEAM_GAME);
        $storage = App::getService('cache.storage');
        assert($storage instanceof Storage);
        // The tests' own cache stores nothing
        $cache = new Cache($storage, 'migration-test', false);
        $cache->save('counts', 'old', [NetteCache::Tags => ['games/counts']]);
        self::assertSame('old', $cache->load('counts'));
        $migration = new GameMigration(
            DB::getConnection(),
            new DibiGameRepository(DB::getConnection()),
            new DibiGameSnapshots(DB::getConnection()),
            App::getServiceByType(RegressionStatCalculator::class) ?? new RegressionStatCalculator(),
            new TableGameLinks(),
            new DibiModeNumbers(DB::getConnection()),
            $cache,
        );

        try {
            $migration->backfill($migration->source(System::Evo5), $this->stoppingAfterTheFirstBatch());
            self::fail('The run was to stop.');
        } catch (Throwable $e) {
            self::assertStringContainsString('Taken over.', $e->getMessage());
        }

        self::assertSame(1, $this->count_('games'));
        self::assertNull($cache->load('counts'));
    }

    #[Test]
    public function a_game_marked_as_sent_stays_sent_without_the_time_of_an_import(): void {
        DB::update('evo5_games', ['sync' => true, 'import_time' => null], ['1 = 1']);
        $options = ['--write' => true, '--mode-mapping' => $this->mapping, '--system' => 'evo5'];
        $this->run_($options);

        self::assertNotNull(DB::query('SELECT [synced_at] FROM [games]')->fetchSingle());
        $again = $this->run_($options + ['--delta' => true]);
        self::assertStringContainsString('evo5 changed games: read 0', $again->getDisplay());
        $verify = $this->run_(['--verify' => true, '--mode-mapping' => $this->mapping, '--system' => 'evo5']);
        self::assertSame(Command::SUCCESS, $verify->getStatusCode(), $verify->getDisplay());
    }

    #[Test]
    public function a_game_that_is_not_migrated_is_reported_as_missing_only(): void {
        $verify = $this->run_(['--verify' => true, '--mode-mapping' => $this->mapping, '--system' => 'evo5']);

        self::assertSame(Command::FAILURE, $verify->getStatusCode(), $verify->getDisplay());
        self::assertStringContainsString('missing 1', $verify->getDisplay());
        self::assertStringContainsString('mode numbers differing 0', $verify->getDisplay());
    }

    #[Test]
    public function a_run_gives_mode_numbers_to_games_migrated_without_them(): void {
        $options = ['--write' => true, '--mode-mapping' => $this->mapping, '--system' => 'evo5'];
        $this->run_($options);
        $numbers = $this->modeNumbers();
        self::assertNotSame([], $numbers);
        DB::delete('game_legacy_modes', ['1 = 1']);

        $this->run_($options);

        self::assertSame($numbers, $this->modeNumbers());
    }

    /** Batches of one game; the run loses its lock in the second batch */
    private function stoppingAfterTheFirstBatch(): GameMigrationOptions {
        $calls = 0;
        return new GameMigrationOptions(
            LegacyModeMappingFile::load($this->mapping),
            write    : true,
            batch    : 1,
            // The first batch calls it when mapping, before its game and before its commit (twice)
            heartbeat: static function () use (&$calls): void {
                if (++$calls === 5) {
                    throw new MigrationLockLost('Taken over.');
                }
            },
        );
    }

    #[Test]
    public function a_kept_copy_without_a_mode_takes_the_number_of_the_one_left_out(): void {
        DB::query('ALTER TABLE [evo5_games] DROP INDEX [start], ADD INDEX [start] ([start])');
        try {
            $older = (int) DB::query('SELECT MAX([id_game]) FROM [evo5_games]')->fetchSingle();
            $mode = (int) DB::query('SELECT [id_mode] FROM [evo5_games] WHERE [id_game] = %i', $older)->fetchSingle();
            $this->storeCopy($older, 'migration-copy');
            DB::update('evo5_games', ['id_mode' => null], ['[id_game] = %i', $older]);

            $run = $this->run_(['--write' => true, '--mode-mapping' => $this->mapping, '--system' => 'evo5']);
            self::assertSame(Command::SUCCESS, $run->getStatusCode(), $run->getDisplay());
            self::assertSame([$older => $mode], $this->modeNumbers());
        } finally {
            DB::delete('evo5_games', ['1 = 1']);
            DB::query('ALTER TABLE [evo5_games] DROP INDEX [start], ADD UNIQUE INDEX [start] ([start])');
        }
    }

    /** @return array<int,int> Stored mode numbers of the evo5 games, by legacy id */
    private function modeNumbers(): array {
        return (new DibiModeNumbers(DB::getConnection()))->byLegacyId(System::Evo5);
    }

    #[Test]
    public function the_mapped_base_mode_decides_about_team_mates_not_the_mode_row_of_the_arena(): void {
        $this->store('evo5', self::TEAM_GAME);
        $row = DB::query('SELECT [id_game] FROM [evo5_games] ORDER BY [id_game] DESC LIMIT 1')->fetchSingle();
        $type = DB::query('SELECT [type] FROM [game_modes] WHERE [id_mode] = 5')->fetchSingle(false);
        // An arena whose own row of the colour switching mode says team, and a title that does not name it
        DB::update('game_modes', ['type' => 'TEAM'], ['[id_mode] = 5']);
        DB::update('evo5_games', ['id_mode' => 5, 'mode_name' => 'SHUFFLE'], ['[id_game] = %i', $row]);
        DB::update('evo5_players', ['hits_own' => 5], ['[id_game] = %i', $row]);

        try {
            $skills = function (string $code, array $extra = []): array {
                file_put_contents($this->mapping, '{"byTitle": {"SHUFFLE": ["' . $code . '", null]}}');
                $run = $this->run_(['--write' => true, '--mode-mapping' => $this->mapping] + $extra);
                self::assertSame(Command::SUCCESS, $run->getStatusCode(), $run->getDisplay());
                return DB::query(
                    'SELECT [p.vest], [p.skill] FROM [game_players] [p] JOIN [games] [g] ON [g.id] = [p.game_id]
                     WHERE [g.mode_name] = %s',
                    'SHUFFLE',
                )->fetchPairs('vest', 'skill', false);
            };
            $teams = $skills('tdm');
            $switching = $skills('barvicky', ['--refresh' => true]);
        } finally {
            DB::update('game_modes', ['type' => $type], ['[id_mode] = 5']);
        }

        self::assertNotSame([], $teams);
        foreach ($teams as $vest => $skill) {
            self::assertGreaterThan($skill, $switching[$vest], 'Vest ' . $vest);
        }
    }

    /**
     * @return iterable<string,array{bool,bool,string}> Whether the older and the newer copy were sent to LaserLiga, and
     *                                                   which of them is migrated
     */
    public static function copiesSent(): iterable {
        yield 'neither was sent' => [false, false, 'older'];
        yield 'only the older one was sent' => [true, false, 'older'];
        yield 'only the newer one was sent' => [false, true, 'newer'];
        yield 'both were sent' => [true, true, 'older'];
    }

    #[Test]
    #[DataProvider('copiesSent')]
    public function one_copy_of_a_game_stored_twice_is_migrated_and_the_other_left_out(bool $olderSent, bool $newerSent, string $kept): void {
        // Upgraded arenas keep a start that is not unique, which is how games got stored twice; a new install does not
        DB::query('ALTER TABLE [evo5_games] DROP INDEX [start], ADD INDEX [start] ([start])');
        try {
            $this->store('evo5', self::TEAM_GAME);
            $older = (int) DB::query('SELECT MAX([id_game]) FROM [evo5_games]')->fetchSingle();
            DB::update('evo5_games', ['sync' => $olderSent], ['[id_game] = %i', $older]);
            $newer = $this->storeCopy($older, 'migration-copy', ['sync' => $newerSent]);
            // Same start, but another result: not a copy
            $other = $this->storeCopy($older, 'migration-other', scoreAdded: 100);
            $options = ['--write' => true, '--mode-mapping' => $this->mapping, '--system' => 'evo5'];
            [$migrated, $left] = $kept === 'older' ? [$older, $newer] : [$newer, $older];

            $run = $this->run_($options);
            self::assertSame(Command::SUCCESS, $run->getStatusCode(), $run->getDisplay());
            self::assertStringContainsString('evo5 second copies of games stored twice, left out: 1', $run->getDisplay());
            self::assertStringContainsString(sprintf('  game %d (', $left), $run->getDisplay());
            self::assertSame(
                [true, false, true],
                array_map($this->isMigrated(...), [$migrated, $left, $other]),
            );
            self::assertSame(4, $this->count_('evo5_games'), 'The legacy games stay as they are');

            $verify = $this->run_(['--verify' => true, '--mode-mapping' => $this->mapping, '--system' => 'evo5']);
            self::assertSame(Command::SUCCESS, $verify->getStatusCode(), $verify->getDisplay());
            self::assertStringContainsString('second copies left out 1', $verify->getDisplay());

            // The copy sent since does not replace the migrated one
            DB::update('evo5_games', ['sync' => true], ['[id_game] = %i', $left]);
            $again = $this->run_($options + ['--delta' => true]);
            self::assertSame(Command::SUCCESS, $again->getStatusCode(), $again->getDisplay());
            self::assertFalse($this->isMigrated($left), $again->getDisplay());
        } finally {
            DB::delete('evo5_games', ['1 = 1']);
            DB::query('ALTER TABLE [evo5_games] DROP INDEX [start], ADD UNIQUE INDEX [start] ([start])');
        }
    }

    #[Test]
    public function a_team_score_beyond_mediumint_is_migrated(): void {
        $this->store('evo5', self::TEAM_GAME);
        $team = (int) DB::query('SELECT MAX([id_team]) FROM [evo5_teams]')->fetchSingle();
        DB::update('evo5_teams', ['score' => 10_584_180], ['[id_team] = %i', $team]);

        $run = $this->run_(['--write' => true, '--mode-mapping' => $this->mapping, '--system' => 'evo5']);

        self::assertSame(Command::SUCCESS, $run->getStatusCode(), $run->getDisplay());
        self::assertSame(10_584_180, (int) DB::query('SELECT MAX([score]) FROM [game_teams]')->fetchSingle());
    }

    #[Test]
    public function the_migrated_copy_takes_over_what_only_the_left_out_one_has_and_keeps_its_own_where_they_differ(): void {
        DB::query('ALTER TABLE [evo5_games] DROP INDEX [start], ADD INDEX [start] ([start])');
        $added = [];
        $insert = static function (string $table, array $values) use (&$added): int {
            DB::insert($table, $values);
            $id = DB::getInsertId();
            $added[] = [$table, $id];

            return $id;
        };
        try {
            $user = $insert('players', ['code' => 'migr-1', 'nickname' => 'Migration test', 'email' => 'migration@test.invalid']);
            $table = $insert('tables', ['name' => 'Migration test']);
            $music = $insert('music', ['name' => 'Migration test', 'file_name' => 'test.mp3']);
            [$keptGroup, $otherGroup] = [$insert('game_groups', ['name' => 'Migration test', 'created_at' => '2026-12-01 10:00:00']), $insert('game_groups', ['name' => 'Other', 'created_at' => '2026-12-01 10:00:00'])];
            $this->store('evo5', self::TEAM_GAME);
            $older = (int) DB::query('SELECT MAX([id_game]) FROM [evo5_games]')->fetchSingle();
            DB::update('evo5_games', ['id_group' => $keptGroup, 'id_music' => null, 'id_table' => null], ['[id_game] = %i', $older]);
            $newer = $this->storeCopy($older, 'migration-copy', ['id_group' => $otherGroup, 'id_music' => $music, 'id_table' => $table]);
            $vest = (int) DB::query('SELECT MIN([vest]) FROM [evo5_players] WHERE [id_game] = %i', $older)->fetchSingle();
            DB::update('evo5_players', ['id_user' => $user], ['[id_game] = %i AND [vest] = %i', $newer, $vest]);
            $tournament = $insert('tournaments', ['name' => 'Migration test', 'format' => 'TEAM', 'start' => '2026-12-01 10:00:00', 'active' => 0, 'points_win' => 3, 'points_loss' => 0, 'points_draw' => 1, 'points_second' => 0, 'points_third' => 0, 'points_other' => '']);
            $insert('tournament_games', ['id_tournament' => $tournament, 'code' => 'migration-copy']);
            $code = (string) DB::query('SELECT [code] FROM [evo5_games] WHERE [id_game] = %i', $older)->fetchSingle();
            $options = ['--mode-mapping' => $this->mapping, '--system' => 'evo5'];
            $linked = static fn (): mixed => DB::query('SELECT [id_table] FROM [table_games] WHERE [code] = %s', $code)->fetchSingle();
            $match = static fn (): mixed => DB::query('SELECT [code] FROM [tournament_games]')->fetchSingle();

            $dry = $this->run_($options);
            self::assertStringContainsString('evo5 values taken over from second copies: 4', $dry->getDisplay());
            self::assertStringContainsString('evo5 values in which copies differ (kept one wins): 1', $dry->getDisplay());
            self::assertStringContainsString(sprintf('game %d (%s): group differs in game %d', $older, $code, $newer), $dry->getDisplay());
            self::assertSame('migration-copy', $match(), 'A dry run changes no link');

            $run = $this->run_($options + ['--write' => true]);
            self::assertSame(Command::SUCCESS, $run->getStatusCode(), $run->getDisplay());
            $migrated = DB::query("SELECT [g.music_id], [g.group_id], [p.user_id] FROM [game_legacy_ids] [m] JOIN [games] [g] ON [g.id] = [m.id] JOIN [game_players] [p] ON [p.game_id] = [g.id] AND [p.vest] = %i WHERE [m.entity] = 'game' AND [m.legacy_id] = %i", $vest, $older)->fetch();
            self::assertNotNull($migrated);
            self::assertSame([$music, $keptGroup, $user], [(int) $migrated->music_id, (int) $migrated->group_id, (int) $migrated->user_id]);
            self::assertSame($code, $match());
            $verify = $this->run_(['--verify' => true] + $options);
            self::assertSame(Command::SUCCESS, $verify->getStatusCode(), $verify->getDisplay());

            // A game of the same start with another result is no copy: a stale link of it to the same table goes
            $this->storeCopy($older, 'migration-different', scoreAdded: 100);
            DB::insert('table_games', ['code' => 'migration-different', 'id_table' => $table]);
            (new TableGameLinks())->reconcile();
            self::assertSame($table, (int) $linked(), 'The installer keeps the link taken over');
            self::assertNull(DB::query('SELECT [id_table] FROM [table_games] WHERE [code] = %s', 'migration-different')->fetchSingle());
        } finally {
            DB::delete('evo5_games', ['1 = 1']);
            DB::query('ALTER TABLE [evo5_games] DROP INDEX [start], ADD UNIQUE INDEX [start] ([start])');
            DB::delete('tournament_games', ['1 = 1']);
            DB::delete('table_games', ['1 = 1']);
            foreach (array_reverse($added) as [$name, $id]) {
                if ($name !== 'tournament_games') {
                    $key = ['players' => 'id_user', 'tables' => 'id_table', 'music' => 'id_music', 'game_groups' => 'id_group', 'tournaments' => 'id_tournament'][$name];
                    DB::delete($name, ['%n = %i', $key, $id]);
                }
            }
        }
    }

    #[Test]
    public function a_delta_run_leaves_a_game_with_a_group_taken_over_alone_until_its_group_changes(): void {
        DB::query('ALTER TABLE [evo5_games] DROP INDEX [start], ADD INDEX [start] ([start])');
        $groups = [];
        try {
            foreach (['Migration test', 'Other'] as $name) {
                DB::insert('game_groups', ['name' => $name, 'created_at' => '2026-12-01 10:00:00']);
                $groups[] = DB::getInsertId();
            }
            $this->store('evo5', self::TEAM_GAME);
            $older = (int) DB::query('SELECT MAX([id_game]) FROM [evo5_games]')->fetchSingle();
            DB::update('evo5_games', ['id_group' => null], ['[id_game] = %i', $older]);
            $this->storeCopy($older, 'migration-copy', ['id_group' => $groups[0]]);
            $options = ['--write' => true, '--mode-mapping' => $this->mapping, '--system' => 'evo5'];
            $group = static fn (): int => (int) DB::query("SELECT [g.group_id] FROM [game_legacy_ids] [m] JOIN [games] [g] ON [g.id] = [m.id] WHERE [m.entity] = 'game' AND [m.legacy_id] = %i", $older)->fetchSingle();
            $this->run_($options);
            self::assertSame($groups[0], $group());

            foreach (['first', 'second'] as $run) {
                $delta = $this->run_($options + ['--delta' => true]);
                self::assertStringContainsString('evo5 changed games: read 0', $delta->getDisplay(), $run);
            }

            DB::update('evo5_games', ['id_group' => $groups[1]], ['[id_game] = %i', $older]);
            $changed = $this->run_($options + ['--delta' => true]);
            self::assertStringContainsString('evo5 changed games: read 1, inserted 0, updated 1', $changed->getDisplay());
            self::assertSame($groups[1], $group());
        } finally {
            DB::delete('evo5_games', ['1 = 1']);
            DB::query('ALTER TABLE [evo5_games] DROP INDEX [start], ADD UNIQUE INDEX [start] ([start])');
            DB::delete('game_groups', ['[id_group] IN %in', $groups]);
        }
    }

    #[Test]
    public function a_delta_run_takes_over_a_game_imported_again_and_keeps_its_roster_link(): void {
        $options = ['--write' => true, '--mode-mapping' => $this->mapping];
        $this->run_($options);
        DB::insert('session_groups', ['name' => 'Migration test', 'created_at' => '2026-12-01 10:00:00']);
        DB::insert('roster_members', ['session_group_id' => DB::getInsertId(), 'name' => 'Member']);
        $member = DB::getInsertId();
        DB::query('UPDATE [game_players] SET [roster_member_id] = %i WHERE [vest] = 2', $member);
        // The console writes the file again with the same header: only the time of the file and a name differ
        $this->store('evo5', self::GAMES['evo5'], written: 1_766_000_600, rename: 'Renamed');

        $delta = $this->run_($options + ['--delta' => true]);

        self::assertStringContainsString('evo5 changed games: read 1, inserted 0, updated 1', $delta->getDisplay());
        self::assertStringContainsString('evo6 changed games: read 0', $delta->getDisplay());
        $player = DB::query(
            'SELECT [p.name], [p.roster_member_id] FROM [game_players] [p] JOIN [games] [g] ON [g.id] = [p.game_id]
             WHERE [g.system] = %s AND [p.vest] = 2',
            'evo5',
        )->fetch();
        self::assertSame(['Renamed', $member], [(string) $player?->name, (int) $player?->roster_member_id]);
        $verify = $this->run_(['--verify' => true, '--mode-mapping' => $this->mapping]);
        self::assertSame(Command::SUCCESS, $verify->getStatusCode(), $verify->getDisplay());
    }

    #[Test]
    public function a_run_whose_lock_is_taken_over_stores_nothing_more_and_says_so(): void {
        $command = App::getServiceByType(MigrateGamesCommand::class);
        self::assertNotNull($command);
        $taking = new class (new MigrationLock($this->redis())) extends BufferedOutput {
            public function __construct(private readonly MigrationLock $other) {
                parent::__construct();
            }

            protected function doWrite(string $message, bool $newline): void {
                parent::doWrite($message, $newline);
                // The run has the lock by now: another one takes it over
                if (str_starts_with($message, 'Migrating.')) {
                    $this->other->acquire(takeOver: true);
                }
            }
        };

        $status = $command->run(new ArrayInput(['--write' => true, '--mode-mapping' => $this->mapping]), $taking);

        $display = $taking->fetch();
        self::assertSame(self::ABORTED, $status, $display);
        self::assertStringContainsString('The migration lock was lost', $display);
        self::assertSame(0, $this->count_('games'));
    }

    #[Test]
    public function the_lock_is_checked_again_before_a_batch_is_committed(): void {
        $migration = App::getServiceByType(GameMigration::class);
        self::assertNotNull($migration);
        $calls = 0;
        // The third call for one game comes after it is written, just before the commit
        $lost = new GameMigrationOptions(
            LegacyModeMappingFile::load($this->mapping),
            write    : true,
            batch    : 1,
            heartbeat: static function () use (&$calls): void {
                if (++$calls === 3) {
                    throw new MigrationLockLost('Taken over.');
                }
            },
        );
        try {
            $migration->backfill($migration->source(System::Evo5), $lost);
            self::fail('The batch was committed.');
        } catch (MigrationLockLost) {
        }

        self::assertSame([0, 0], [$this->count_('games'), $this->count_('game_legacy_ids')]);
    }

    #[Test]
    public function no_run_stores_a_regression_model_and_a_run_that_only_reads_writes_nothing_at_all(): void {
        $this->storeGamesForRegression();
        // A model the arena stored long ago, in PHP's serialization: Info::get() would write it back in the new one
        $old = serialize(new RegressionStatCalculator()->calculateHitRegression(GameModeType::TEAM));
        DB::insert('page_info', ['key' => 'hitModelTEAM', 'value' => $old]);
        $this->clearCaches();
        $before = $this->stored();

        $dry = $this->run_(['--mode-mapping' => $this->mapping]);
        self::assertSame(Command::SUCCESS, $dry->getStatusCode(), $dry->getDisplay());
        self::assertStringContainsString('evo5 new games: read 14, inserted 14', $dry->getDisplay());
        $this->run_(['--verify' => true, '--mode-mapping' => $this->mapping]);
        self::assertSame($before, $this->stored());

        $written = $this->run_(['--write' => true, '--mode-mapping' => $this->mapping]);
        self::assertSame(Command::SUCCESS, $written->getStatusCode(), $written->getDisplay());
        self::assertSame(15, $this->count_('games'));
        self::assertSame(
            [['hitModelTEAM', $old]],
            array_map(
                static fn ($row): array => [$row->key, $row->value],
                DB::query('SELECT [key], [value] FROM [page_info]')->fetchAll(),
            ),
            'The arena counts live games with its own stored models.',
        );
    }

    #[Test]
    public function a_run_that_only_reads_works_for_a_database_user_who_may_only_read(): void {
        $this->storeGamesForRegression();
        $app = App::getServiceByType(Connection::class);
        self::assertNotNull($app);
        DB::query("CREATE USER IF NOT EXISTS 'lac_migrate_ro'@'%' IDENTIFIED BY 'ro'");
        DB::query("GRANT SELECT, SHOW VIEW ON %n.* TO 'lac_migrate_ro'@'%'", (string) DB::query('SELECT DATABASE()')->fetchSingle());
        $config = App::getContainer()->getParameters()['db'];
        self::assertIsArray($config);
        /** @var array<string, mixed> $config */
        $config = ['user' => 'lac_migrate_ro', 'password' => 'ro'] + $config;
        $cache = App::getServiceByType(Cache::class);
        $mapper = App::getServiceByType(Mapper::class);
        $regression = App::getServiceByType(RegressionStatCalculator::class) ?? new RegressionStatCalculator();
        self::assertNotNull($cache);
        self::assertNotNull($mapper);
        $readOnly = new Connection($cache, $mapper, $config, 'select-only', new NullLogger());
        $command = new MigrateGamesCommand(
            new GameMigration(
                $readOnly,
                new DibiGameRepository($readOnly),
                new DibiGameSnapshots($readOnly),
                $regression,
                new TableGameLinks(),
                new DibiModeNumbers($readOnly),
                $cache,
            ),
            new MigrationLock($this->redis()),
            new ReadOnlyRun($mapper, $config),
        );

        // Whatever still goes through the application's connection is that user's too
        DB::init($readOnly);
        try {
            $dry = new CommandTester($command);
            $dry->execute(['--mode-mapping' => $this->mapping]);
            $verify = new CommandTester($command);
            $verify->execute(['--verify' => true, '--mode-mapping' => $this->mapping]);
        } finally {
            DB::init($app);
            $readOnly->close();
            DB::query("DROP USER 'lac_migrate_ro'@'%'");
        }

        self::assertSame(Command::SUCCESS, $dry->getStatusCode(), $dry->getDisplay());
        self::assertStringContainsString('evo5 new games: read 14, inserted 14', $dry->getDisplay());
        self::assertStringContainsString('evo5: checked 14, match 0, mismatches 0, missing 14', $verify->getDisplay());
    }

    #[Test]
    public function the_read_only_run_refuses_to_write_and_leaves_the_application_as_it_was(): void {
        $readOnly = App::getServiceByType(ReadOnlyRun::class);
        self::assertNotNull($readOnly);
        $cache = App::getService('cache');

        try {
            $readOnly(static fn () => DB::insert('page_info', ['key' => 'migration-test', 'value' => '1']));
            self::fail('The database accepted a write.');
        } catch (Throwable $e) {
            self::assertStringContainsString('READ ONLY', $e->getMessage());
        }

        self::assertSame($cache, App::getService('cache'));
        DB::insert('page_info', ['key' => 'migration-test', 'value' => '1']);
        self::assertSame(1, $this->count_('page_info'));
    }

    #[Test]
    public function only_one_run_writes_the_lock_of_a_killed_one_can_be_taken_over(): void {
        $options = ['--write' => true, '--mode-mapping' => $this->mapping];
        // A run that was killed: nothing renews or releases its lock
        $killed = new MigrationLock($this->redis());
        self::assertTrue($killed->acquire());
        self::assertLessThanOrEqual(MigrationLock::TTL, $this->redis()->ttl('games-migrate:lock'));

        $refused = $this->run_($options);
        self::assertSame(self::ABORTED, $refused->getStatusCode(), $refused->getDisplay());
        self::assertStringContainsString('process ' . getmypid() . ' on ' . gethostname(), $refused->getDisplay());
        self::assertStringContainsString('--take-over', $refused->getDisplay());
        self::assertSame(0, $this->count_('games'));

        $taken = $this->run_($options + ['--take-over' => true]);
        self::assertSame(Command::SUCCESS, $taken->getStatusCode(), $taken->getDisplay());
        self::assertSame(2, $this->count_('games'));
        self::assertNull($killed->holder(), 'A finished run releases the lock.');

        // Had the other run been alive, it would stop before its next game
        $this->expectException(RuntimeException::class);
        $killed->renew();
    }

    #[Test]
    public function a_signal_stops_the_run_before_the_next_game_and_releases_the_lock(): void {
        $command = App::getServiceByType(MigrateGamesCommand::class);
        self::assertNotNull($command);
        self::assertFalse($command->handleSignal(SIGTERM));

        $stopped = $this->run_(['--write' => true, '--mode-mapping' => $this->mapping]);

        self::assertSame(self::ABORTED, $stopped->getStatusCode(), $stopped->getDisplay());
        self::assertStringContainsString('Stopped.', $stopped->getDisplay());
        self::assertSame([0, 0], [$this->count_('games'), $this->count_('game_legacy_ids')]);
        self::assertNull(new MigrationLock($this->redis())->holder());
    }

    #[Test]
    public function a_run_that_fails_inside_a_batch_keeps_the_batches_before_it_and_continues_there(): void {
        $this->store('evo5', self::TEAM_GAME);
        $migration = App::getServiceByType(GameMigration::class);
        self::assertNotNull($migration);
        $calls = 0;
        // Three calls per batch of one game (mapped, written, before the commit): the fifth is inside the second one
        $failing = new GameMigrationOptions(
            LegacyModeMappingFile::load($this->mapping),
            write    : true,
            batch    : 1,
            heartbeat: static function () use (&$calls): void {
                if (++$calls === 5) {
                    throw new RuntimeException('The process died.');
                }
            },
        );
        try {
            $migration->backfill($migration->source(System::Evo5), $failing);
            self::fail('The run did not fail.');
        } catch (RuntimeException $e) {
            self::assertSame('The process died.', $e->getMessage());
        }
        self::assertSame([1, 1], [$this->count_('games'), $this->count_games_mapped()]);

        $again = $this->run_(['--write' => true, '--mode-mapping' => $this->mapping, '--system' => 'evo5']);

        self::assertStringContainsString('evo5 new games: read 1, inserted 1', $again->getDisplay());
        self::assertSame(2, $this->count_('games'));
    }

    #[Test]
    public function a_game_the_tables_cannot_hold_is_named_left_out_and_migrated_by_a_delta_run_once_repaired(): void {
        // The first evo5 game is broken, a later one is fine; the evo6 game has the code of that later one
        $this->store('evo5', self::TEAM_GAME);
        $broken = (int) DB::query('SELECT MIN([id_game]) FROM [evo5_games]')->fetchSingle();
        // A column the legacy table holds and the unified one does not
        DB::query('UPDATE [evo5_games] SET [file_number] = 70000 WHERE [id_game] = %i', $broken);
        DB::query('UPDATE [evo6_games] SET [code] = (SELECT [code] FROM [evo5_games] WHERE [id_game] <> %i)', $broken);
        $expected = 'evo5 new games: read 2, inserted 1, updated 0, left out 1 {"unstorable":1}';
        $named = 'The legacy evo5 game ' . $broken . ' cannot be stored: games.file_number = 70000 does not fit the column';
        $options = ['--write' => true, '--mode-mapping' => $this->mapping];

        foreach ([[], $options] as $run) {
            $tester = $this->run_($run);
            self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
            $display = $tester->getDisplay();
            self::assertStringContainsString($expected, $display);
            self::assertStringContainsString($named, $display);
            // The dry run sees the code of the other system's game too
            self::assertStringContainsString('evo6 new games: read 1, inserted 0, updated 0, left out 1 {"duplicate-code":1}', $display);
        }
        self::assertSame(1, $this->count_('games'));

        DB::query('UPDATE [evo5_games] SET [file_number] = 7 WHERE [id_game] = %i', $broken);
        $delta = $this->run_($options + ['--delta' => true]);

        // The repaired game is older than the migrated ones; the evo6 game with its code is still left out
        self::assertStringContainsString('evo5 new games: read 1, inserted 1', $delta->getDisplay());
        self::assertSame(Command::FAILURE, $delta->getStatusCode(), $delta->getDisplay());
        self::assertSame(2, $this->count_('games'));
    }

    #[Test]
    public function verify_reports_a_snapshot_that_is_not_the_one_the_mapping_gives(): void {
        $catalogue = App::getServiceByType(DibiModeCatalogue::class);
        self::assertNotNull($catalogue);
        $catalogue->save(GameMode::fromArray([
            'code'     => 'migration-test',
            'name'     => 'Migration test',
            'type'     => 'SOLO',
            'rankable' => false,
            'presets'  => [],
        ]));
        $title = (string) DB::query('SELECT [mode_name] FROM [evo5_games]')->fetchSingle();
        file_put_contents($this->mapping, json_encode(['byTitle' => [$title => ['migration-test', null]]], JSON_THROW_ON_ERROR));
        $this->run_(['--write' => true, '--mode-mapping' => $this->mapping, '--system' => 'evo5']);
        self::assertSame(1, $this->count_('game_snapshots'));
        $verify = ['--verify' => true, '--mode-mapping' => $this->mapping, '--system' => 'evo5'];
        self::assertSame(Command::SUCCESS, $this->run_($verify)->getStatusCode());

        DB::query('UPDATE [game_snapshots] SET [rankable] = 1 - [rankable]');
        $changed = $this->run_($verify);

        self::assertSame(Command::FAILURE, $changed->getStatusCode(), $changed->getDisplay());
        self::assertStringContainsString('snapshots differing 1', $changed->getDisplay());
    }

    #[Test]
    public function the_id_map_of_a_run_that_writes_nothing_stays_the_same_size(): void {
        DB::insert('game_legacy_ids', ['entity' => 'game', 'system' => 'evo5', 'legacy_id' => 1_000_000, 'id' => 7]);
        $connection = App::getServiceByType(Connection::class);
        self::assertNotNull($connection);
        $map = new DibiLegacyIdMap($connection, 100);
        $lookUp = static function (int $from, int $to) use ($map): int {
            for ($id = $from; $id < $to; ++$id) {
                $map->find(LegacyEntity::Game, System::Evo5, $id);
            }
            gc_collect_cycles();

            return memory_get_usage();
        };

        $after = $lookUp(1, 1_000);
        // 5 000 more ids would be about 400 kB if they were all kept
        self::assertLessThan($after + 100_000, $lookUp(1_000, 6_000));
        self::assertSame(7, $map->find(LegacyEntity::Game, System::Evo5, 1_000_000));

        // An entry waiting to be written is not forgotten, so it is neither written twice nor given another id
        $map->record(LegacyEntity::Game, System::Evo5, 6_500, 8);
        $lookUp(1, 500);
        $map->record(LegacyEntity::Game, System::Evo5, 6_500, 8);
        $map->flush();
        $lookUp(1, 500);
        self::assertSame(8, $map->find(LegacyEntity::Game, System::Evo5, 6_500));
        self::assertSame(2, $this->count_games_mapped());
    }

    #[Test]
    public function a_failure_while_a_signal_waits_is_reported_with_the_game_not_as_a_stop(): void {
        $catalogue = App::getServiceByType(DibiModeCatalogue::class);
        self::assertNotNull($catalogue);
        $catalogue->save(GameMode::fromArray(['code' => 'migration-test', 'name' => 'Migration test', 'type' => 'SOLO', 'rankable' => false, 'presets' => []]));
        $title = (string) DB::query('SELECT [mode_name] FROM [evo5_games]')->fetchSingle();
        file_put_contents($this->mapping, json_encode(['byTitle' => [$title => ['migration-test', null]]], JSON_THROW_ON_ERROR));
        $command = App::getServiceByType(MigrateGamesCommand::class);
        $connection = App::getServiceByType(Connection::class);
        self::assertNotNull($command);
        self::assertNotNull($connection);
        // The snapshot cannot be stored, and the signal arrives while the game is being written
        DB::query("CREATE TRIGGER [migration_test] BEFORE INSERT ON [game_snapshots] FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no room'");
        $signal = static function (Event $event) use ($command): void {
            if (str_starts_with(ltrim($event->sql), 'INSERT INTO `games`')) {
                $command->handleSignal(SIGTERM);
            }
        };
        $connection->connection->onEvent[] = $signal;
        try {
            $failed = $this->run_(['--write' => true, '--mode-mapping' => $this->mapping, '--system' => 'evo5']);
            self::assertSame(self::ABORTED, $failed->getStatusCode(), $failed->getDisplay());
            self::assertStringContainsString('Aborted: The legacy evo5 game', $failed->getDisplay());
            self::assertStringContainsString('no room', $failed->getDisplay());
            self::assertStringNotContainsString('Stopped.', $failed->getDisplay());
        } finally {
            array_pop($connection->connection->onEvent);
            DB::query('DROP TRIGGER [migration_test]');
            // The flag of the signal is the command's; a later run must not inherit it
            new ReflectionProperty($command, 'stopRequested')->setValue($command, false);
        }
        self::assertSame(0, $this->count_('games'));
    }

    #[Test]
    public function the_exit_code_is_zero_only_when_every_legacy_game_moved_and_matches(): void {
        $this->store('evo5', self::TEAM_GAME);
        $options = ['--write' => true, '--mode-mapping' => $this->mapping];
        $verify = ['--verify' => true, '--mode-mapping' => $this->mapping];
        self::assertSame(Command::SUCCESS, $this->run_([])->getStatusCode(), 'a dry run that leaves nothing out');
        self::assertSame(Command::FAILURE, $this->run_(['--limit' => '1'])->getStatusCode(), 'a dry run of a part');

        self::assertSame(Command::FAILURE, $this->run_($options + ['--limit' => '1'])->getStatusCode(), 'a game left behind');
        self::assertSame(Command::SUCCESS, $this->run_($options)->getStatusCode(), 'everything moved');
        self::assertSame(Command::SUCCESS, $this->run_($verify)->getStatusCode(), 'everything matches');

        $deleted = (int) DB::query('SELECT MIN([id_game]) FROM [evo5_games]')->fetchSingle();
        DB::query('DELETE FROM [evo5_games] WHERE [id_game] = %i', $deleted);
        $gone = $this->run_($verify);

        self::assertSame(Command::FAILURE, $gone->getStatusCode(), $gone->getDisplay());
        self::assertStringContainsString('gone from the legacy tables: ' . $deleted . "\n", $gone->getDisplay());
    }

    #[Test]
    public function every_game_left_out_is_listed_with_verbose_output(): void {
        $columns = array_diff_key(DB::query('SELECT * FROM [evo5_games]')->fetch()?->toArray() ?? [], ['id_game' => true]);
        for ($i = 1; $i <= 21; ++$i) {
            DB::insert('evo5_games', ['code' => 'migration-test-' . $i, 'start' => $columns['start']->modify('+' . $i . ' days'), 'file_number' => 70000] + $columns);
        }

        $short = $this->run_(['--system' => 'evo5'])->getDisplay();
        $command = App::getServiceByType(MigrateGamesCommand::class);
        self::assertNotNull($command);
        $verbose = new CommandTester($command);
        $verbose->execute(['--system' => 'evo5'], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        self::assertStringContainsString('(20 of 21 shown; -v shows all)', $short);
        self::assertSame(20, substr_count($short, 'cannot be stored'));
        self::assertSame(21, substr_count($verbose->getDisplay(), 'cannot be stored'));
    }

    #[Test]
    public function a_batch_is_committed_under_a_database_lock_that_a_run_taking_over_waits_for(): void {
        $migration = App::getServiceByType(GameMigration::class);
        self::assertNotNull($migration);
        $held = [];
        $options = new GameMigrationOptions(
            LegacyModeMappingFile::load($this->mapping),
            write    : true,
            heartbeat: static function () use (&$held): void {
                $held[] = DB::query('SELECT IS_USED_LOCK(CONCAT(%s, MD5(DATABASE())))', DibiGameWriter::COMMIT_LOCK)->fetchSingle() !== null;
            },
        );

        $migration->backfill($migration->source(System::Evo5), $options);

        // Mapped without it; written, and checked before the writer's transaction and LAC's around it commit, with it
        self::assertSame([false, true, true, true], $held);
        self::assertNull(DB::query('SELECT IS_USED_LOCK(%s)', DibiGameWriter::COMMIT_LOCK)->fetchSingle());
    }

    /** @param array<string, string|bool> $options */
    private function run_(array $options): CommandTester {
        $command = App::getServiceByType(MigrateGamesCommand::class);
        self::assertNotNull($command);
        $tester = new CommandTester($command);
        $tester->execute($options);

        return $tester;
    }

    private function count_(string $table): int {
        return (int) DB::query('SELECT COUNT(*) FROM %n', $table)->fetchSingle();
    }

    private function count_games_mapped(): int {
        return (int) DB::query("SELECT COUNT(*) FROM [game_legacy_ids] WHERE [entity] = 'game'")->fetchSingle();
    }

    private function redis(): Redis {
        $redis = App::getService('redis');
        self::assertInstanceOf(Redis::class, $redis);

        return $redis;
    }

    private function isMigrated(int $legacyId): bool {
        return (int) DB::query("SELECT COUNT(*) FROM [game_legacy_ids] WHERE [entity] = 'game' AND [system] = 'evo5' AND [legacy_id] = %i", $legacyId)->fetchSingle() === 1;
    }

    /**
     * Store a game again with the same start, teams, players and hits, as arenas did.
     *
     * @param array<string,mixed> $game Columns of the game that differ
     */
    private function storeCopy(int $original, string $code, array $game = [], int $scoreAdded = 0): int {
        $rows = static fn (string $table, string $where, mixed ...$args): array => array_map(
            static fn ($row): array => $row->toArray(),
            DB::query('SELECT * FROM %n WHERE ' . $where, $table, ...$args)->fetchAll(),
        );
        [$row] = $rows('evo5_games', '[id_game] = %i', $original);
        DB::insert('evo5_games', ['id_game' => null, 'code' => $code] + $game + $row);
        $id = DB::getInsertId();
        $teams = [];
        foreach ($rows('evo5_teams', '[id_game] = %i', $original) as $team) {
            DB::insert('evo5_teams', ['id_team' => null, 'id_game' => $id] + $team);
            $teams[$team['id_team']] = DB::getInsertId();
        }
        $players = [];
        foreach ($rows('evo5_players', '[id_game] = %i', $original) as $player) {
            // Without the column the database computes
            $columns = array_diff_key($player, ['kd' => true]);
            DB::insert('evo5_players', [
                'id_player' => null,
                'id_game'   => $id,
                'id_team'   => $teams[$player['id_team']],
                'score'     => $player['score'] + $scoreAdded,
            ] + $columns);
            $players[$player['id_player']] = DB::getInsertId();
        }
        foreach ($rows('evo5_hits', '[id_player] IN %in', array_keys($players)) as $hit) {
            DB::insert('evo5_hits', ['id_player' => $players[$hit['id_player']], 'id_target' => $players[$hit['id_target']]] + $hit);
        }

        return $id;
    }

    /**
     * Team games that differ enough for the regression models to be computed from them: copies of one golden game with
     * other lengths, team sizes and hits.
     */
    private function storeGamesForRegression(): void {
        $this->store('evo5', self::TEAM_GAME);
        $original = (int) DB::query('SELECT MAX([id_game]) FROM [evo5_games]')->fetchSingle();
        $rows = fn (string $table): array => array_map(
            static fn ($row): array => $row->toArray(),
            DB::query('SELECT * FROM %n WHERE [id_game] = %i', $table, $original)->fetchAll(),
        );
        [$game] = $rows('evo5_games');
        $teams = $rows('evo5_teams');
        // Without the column the database computes
        $players = array_map(static fn (array $player): array => array_diff_key($player, ['kd' => true]), $rows('evo5_players'));
        for ($i = 1; $i <= 12; ++$i) {
            DB::insert('evo5_games', [
                'id_game' => null,
                'code'    => 'migration-test-' . $i,
                'start'   => $game['start']->modify('+' . $i . ' days'),
                'end'     => $game['end']->modify('+' . $i . ' days')->modify('+' . (($i * 7) % 11) . ' minutes'),
            ] + $game);
            $id = DB::getInsertId();
            foreach ($teams as $index => $team) {
                DB::insert('evo5_teams', ['id_team' => null, 'id_game' => $id] + $team);
                $teamId = DB::getInsertId();
                // The first team loses up to two players, the second up to three
                $lost = $index === 0 ? $i % 3 : $i % 4;
                foreach ($players as $player) {
                    if ($player['id_team'] !== $team['id_team'] || $lost-- > 0) {
                        continue;
                    }
                    DB::insert('evo5_players', [
                        'id_player' => null,
                        'id_game'   => $id,
                        'id_team'   => $teamId,
                        'hits'      => $player['hits'] + ($i * $player['vest']) % 13,
                        'deaths'    => $player['deaths'] + ($i + $player['vest']) % 7,
                    ] + $player);
                }
            }
        }
        $calculator = new RegressionStatCalculator();
        self::assertNotSame([], $calculator->calculateHitRegression(GameModeType::TEAM), 'The models cannot be computed.');
    }

    /**
     * Everything a run could write to: every table of the database and every Redis key.
     *
     * @return array<string, mixed>
     */
    private function stored(): array {
        $stored = [];
        foreach (DB::query('SHOW FULL TABLES WHERE [Table_type] = %s', 'BASE TABLE')->fetchAll() as $row) {
            $table = (string) array_values($row->toArray())[0];
            $stored['table ' . $table] = DB::query('CHECKSUM TABLE %n', $table)->fetch()?->Checksum;
        }
        $keys = $this->redis()->keys('*');
        self::assertIsArray($keys);
        sort($keys);
        foreach ($keys as $key) {
            $stored['redis ' . $key] = $this->redis()->dump($key);
        }

        return $stored;
    }

    private function clearCaches(): void {
        Info::clearStaticCache();
        GameModeFactory::clearStaticCache();
        GameFactory::clearStaticCache();
        ModelRepository::clearInstances();
        $cache = App::getServiceByType(Cache::class);
        self::assertNotNull($cache);
        $cache->clean([Cache::All => true]);
    }

    private function clean(): void {
        foreach (['evo5_games', 'evo6_games', 'games', 'game_legacy_ids', 'page_info'] as $table) {
            DB::delete($table, ['1 = 1']);
        }
        DB::delete('session_groups', ['[name] = %s', 'Migration test']);
        DB::query("DELETE FROM [mode_catalogue] WHERE [code] = 'migration-test'");
        $this->redis()->del('games-migrate:lock');
        $this->clearCaches();
    }

    /** Store a golden result file as today's import does, without the meta data naming music and groups. */
    private function store(string $system, string $file, int $written = 1_766_000_000, ?string $rename = null): void {
        $content = preg_replace('/^(GROUP\{[^,]*,)[^,}]*/m', '$1', (string) file_get_contents(self::FIXTURES . $file));
        self::assertIsString($content);
        if ($rename !== null) {
            $content = (string) preg_replace('/^(PACK\{2,)[^,]*/m', '${1}' . $rename, $content);
        }
        $parser = App::getService('result.parser.' . $system);
        self::assertInstanceOf(AbstractResultsParser::class, $parser);
        $parser->setSource($file, $content, $written);
        $game = $parser->parse();
        self::assertInstanceOf(Game::class, $game);
        $game->importTime = new DateTimeImmutable('2026-12-01 10:00:00');
        self::assertTrue(GameSaver::save($game));
    }
}
