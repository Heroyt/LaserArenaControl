<?php

declare(strict_types=1);

namespace App\Game\Application;

use App\Arena\Tables\Services\TableGameLinks;
use App\Competition\Models\Game as TournamentGame;
use App\Game\Infrastructure\DibiModeNumbers;
use App\Game\Infrastructure\EachMappedGame;
use App\Game\Infrastructure\LacGuns;
use App\Game\Infrastructure\LacLegacyMetaDecoder;
use App\Game\Infrastructure\LegacyGamesWithoutSecondCopies;
use App\Game\Infrastructure\LegacyRegressionModels;
use App\Game\Infrastructure\MigratedGameWriter;
use App\Game\Infrastructure\ModeNumberComparison;
use App\Game\Infrastructure\SentWithoutImportTime;
use App\Game\Infrastructure\SnapshotComparison;
use App\GameModels\Tools\Lasermaxx\RegressionStatCalculator;
use Closure;
use Dibi\Exception;
use Lsr\Caching\Cache;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\DibiGameRepository;
use Lsr\LgDomain\Db\DibiGameSnapshots;
use Lsr\LgDomain\Db\Migration\DibiGameWriter;
use Lsr\LgDomain\Db\Migration\DibiLegacyIdMap;
use Lsr\LgDomain\Db\Migration\DibiLegacyModeCatalogue;
use Lsr\LgDomain\Db\Migration\DryRunGameWriter;
use Lsr\LgDomain\Db\Migration\SchemaNotNullColumns;
use Lsr\LgDomain\Db\Migration\UnifiedColumnLimits;
use Lsr\LgDomain\Db\Migration\UnstorableGames;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\Legacy\LegacyRow;
use Lsr\LgDomain\Migration\LegacyGameMapper;
use Lsr\LgDomain\Migration\LegacyIds;
use Lsr\LgDomain\Migration\LegacyMigrator;
use Lsr\LgDomain\Migration\LegacyModeStage;
use Lsr\LgDomain\Migration\MappingContext;
use Lsr\LgDomain\Migration\MigrationReport;
use Lsr\LgDomain\Migration\RecalculationStage;
use Lsr\LgDomain\Migration\Verify\MigrationVerifier;
use Lsr\LgDomain\Migration\Verify\VerificationReport;
use Lsr\LgDomain\Mode\ObservedSettings;
use Lsr\LgDomain\Mode\Setting\StandardSettings;
use Lsr\LgDomain\Skill\SkillCalculator;

/**
 * The migration of LAC's legacy games into the unified schema (LAC-36), over the pipeline of lsr/lg-domain: the legacy
 * tables are only read. The skill is recalculated with the arena's models (D-128) and the legacy value kept in the meta.
 * The legacy mode number of each game is kept beside it ({@see DibiModeNumbers}).
 */
final readonly class GameMigration
{
    public function __construct(
        private Connection               $db,
        private DibiGameRepository       $games,
        private DibiGameSnapshots        $snapshots,
        private RegressionStatCalculator $regression,
        private TableGameLinks           $tables,
        private DibiModeNumbers          $modeNumbers,
        private Cache                    $cache,
    ) {
    }

    /** The same migration over another connection, for the runs that must only read. */
    public function on(Connection $db): self {
        return new self(
            $db,
            new DibiGameRepository($db),
            new DibiGameSnapshots($db),
            $this->regression,
            $this->tables,
            new DibiModeNumbers($db),
            $this->cache,
        );
    }

    /**
     * The legacy games a run works with: second copies of games stored twice are left out. Read once for a run.
     *
     * @throws Exception
     */
    public function source(System $system): LegacyGamesWithoutSecondCopies {
        return LegacyGamesWithoutSecondCopies::of($this->db, $system);
    }

    /**
     * The games not migrated yet: the new ones, and the ones left out before. A run that stopped continues after its last batch.
     *
     * @param int|null $limit Stop after this many games
     */
    public function backfill(LegacyGamesWithoutSecondCopies $source, GameMigrationOptions $options, ?int $limit = null): GameMigrationResult {
        return $this->run($source, $options, static fn (LegacyMigrator $migrator): MigrationReport => $migrator->migrateNew($source->system, $limit));
    }

    /**
     * Read the legacy games again: a migrated one is updated, a missing one is added.
     *
     * @param list<int> $legacyIds
     */
    public function refresh(LegacyGamesWithoutSecondCopies $source, GameMigrationOptions $options, array $legacyIds): GameMigrationResult {
        return $this->run($source, $options, static fn (LegacyMigrator $migrator): MigrationReport => $migrator->refresh($source->system, $legacyIds));
    }

    /**
     * Migrated games whose legacy row changed since: imported again (the time of the result file or the end of the game
     * in its header changed), another group, or sent to LaserLiga. A change of the scores or players alone, made without
     * an import, is not seen; a refresh takes it over. The group is compared with the one the game is migrated with,
     * also when it is taken over from a left-out copy.
     *
     * @return list<int> Legacy ids
     * @throws Exception
     */
    public function changedGames(LegacyGamesWithoutSecondCopies $source): array {
        $taken = $source->takenGroups();
        $rows = QueryRows::fetch(
            $this->db,
            "SELECT [g.id_game], [g.id_group], [u.group_id],
                    NOT ([g.import_time] <=> [u.import_time]) OR NOT ([g.file_time] <=> [u.file_time])
                    OR ([g.sync] = 1) <> ([u.synced_at] IS NOT NULL) AS [changed]
             FROM %n [g]
             JOIN [game_legacy_ids] [m] ON [m.entity] = 'game' AND [m.system] = %s AND [m.legacy_id] = [g.id_game]
             JOIN [games] [u] ON [u.id] = [m.id]
             WHERE NOT ([g.import_time] <=> [u.import_time]) OR NOT ([g.file_time] <=> [u.file_time])
                OR NOT ([g.id_group] <=> [u.group_id]) OR [g.id_game] IN %in
                OR ([g.sync] = 1) <> ([u.synced_at] IS NOT NULL)
             ORDER BY [g.id_game]",
            $source->system->value . '_games',
            $source->system->value,
            // No game has the id 0: an empty list is not valid SQL
            $taken === [] ? [0] : array_keys($taken),
        );
        $changed = array_filter(
            $rows,
            static fn ($row): bool => $row->bool('changed') || ($taken[$row->int('id_game')] ?? $row->intOrNull('id_group')) !== $row->intOrNull('group_id'),
        );

        return array_values(array_map(static fn ($row): int => $row->int('id_game'), $changed));
    }

    /**
     * @return list<int> Ids of every legacy game of the system
     * @throws Exception
     */
    public function legacyGames(System $system): array {
        $rows = QueryRows::fetch($this->db, 'SELECT [id_game] FROM %n ORDER BY [id_game]', $system->value . '_games');

        return array_map(static fn ($row): int => $row->int('id_game'), $rows);
    }

    /**
     * Whether more than this many legacy games of the system are not migrated.
     *
     * @throws Exception
     */
    public function unmigrated(LegacyGamesWithoutSecondCopies $source, int $moreThan = 0): bool {
        $count = 0;
        foreach (LegacyIds::unmapped($source, new DibiLegacyIdMap($this->db), $source->system) as $ignored) {
            if (++$count > $moreThan) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compare every legacy game, its snapshot and its mode number with what is stored for it.
     *
     * @return array{VerificationReport, list<string>, list<string>} The games, the ones whose snapshot differs, and the
     *                                                               ones whose mode number differs
     */
    public function verify(LegacyGamesWithoutSecondCopies $source, GameMigrationOptions $options): array {
        $ids = new DibiLegacyIdMap($this->db);
        $snapshots = new SnapshotComparison($this->snapshots);
        $numbers = new ModeNumberComparison($this->modeNumbers->byLegacyId($source->system));
        $verifier = new MigrationVerifier(
            $source,
            LegacyGameMapper::lasermaxx(),
            $ids,
            $this->games,
            $this->context($ids, $options),
            SchemaNotNullColumns::fromNeon(ROOT . 'vendor/lsr/lg-domain/migrations.neon'),
            [...$this->heartbeat($options), $this->modeStage($options), new SentWithoutImportTime(), $snapshots, $numbers],
        );
        $report = $verifier->verify($source->system, batchSize: $options->batch);

        return [$report, $snapshots->differing, $numbers->differing];
    }

    /**
     * @param Closure(LegacyMigrator): MigrationReport $migrate
     */
    private function run(LegacyGamesWithoutSecondCopies $source, GameMigrationOptions $options, Closure $migrate): GameMigrationResult {
        $ids = new DibiLegacyIdMap($this->db);
        // The mode stage before the recalculation: the base mode decides whether a game has team mates
        $stages = [...$this->heartbeat($options), $this->modeStage($options), new SentWithoutImportTime()];
        if ($options->recalculate) {
            $models = new LegacyRegressionModels($this->regression);
            array_push($stages, $models, new RecalculationStage(new SkillCalculator($models, new LacGuns())));
        }
        $unstorable = new UnstorableGames(UnifiedColumnLimits::fromNeon(ROOT . 'vendor/lsr/lg-domain/migrations.neon'));
        $heartbeat = $options->heartbeat ?? static function (): void {
        };
        $migrator = new LegacyMigrator(
            $source,
            LegacyGameMapper::lasermaxx(),
            $ids,
            $options->write
                ? new MigratedGameWriter(
                    $this->db,
                    new DibiGameWriter($this->db, $this->games, $this->snapshots, $ids, $unstorable, $heartbeat),
                    $this->modeNumbers,
                    $this->cache,
                    $heartbeat,
                )
                : new DryRunGameWriter($this->db, $unstorable, $options->uniqueKeys),
            $this->context($ids, $options),
            $stages,
            $options->batch,
        );

        $report = $migrate($migrator);
        // The library counts what it gave the writer as written
        $report->updated -= $unstorable->updates;
        $report->inserted -= count($unstorable->messages) - $unstorable->updates;
        if ($options->write) {
            $this->modeNumbers->copy($source->system, $source->modesTakenOver());
            $this->linkSecondCopies($source);
        }

        return new GameMigrationResult($report, $unstorable->messages);
    }

    /**
     * Tournament matches that point to a code no stored game has. They show as not played.
     *
     * @return list<int> Match ids
     *
     * @throws Exception
     */
    public function matchesWithoutGame(): array {
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [m.id_game] FROM %n [m]
             WHERE [m.code] IS NOT NULL AND NOT EXISTS (SELECT 1 FROM [games] [g] WHERE [g.code] = [m.code])
             ORDER BY [m.id_game]',
            TournamentGame::TABLE,
        );

        return array_map(static fn (LegacyRow $row): int => $row->int('id_game'), $rows);
    }

    /**
     * Links by code, which the unified tables do not store: the table of a left-out copy goes to the kept code, and a
     * tournament match of a left-out copy points to the kept one.
     *
     * @throws Exception
     */
    private function linkSecondCopies(LegacyGamesWithoutSecondCopies $source): void {
        foreach ($source->tableLinks as $code => $table) {
            $this->tables->link((string) $code, $table);
        }
        foreach ($source->tournamentCodes as $left => $kept) {
            $this->db->query('UPDATE %n SET [code] = %s WHERE [code] = %s', TournamentGame::TABLE, $kept, (string) $left);
        }
    }

    /** @return list<EachMappedGame> */
    private function heartbeat(GameMigrationOptions $options): array {
        return $options->heartbeat === null ? [] : [new EachMappedGame($options->heartbeat)];
    }

    private function context(DibiLegacyIdMap $ids, GameMigrationOptions $options): MappingContext {
        return new MappingContext($ids, new LacLegacyMetaDecoder(), new DibiLegacyModeCatalogue($this->db), deathOwn: $options->deathOwn);
    }

    private function modeStage(GameMigrationOptions $options): LegacyModeStage {
        return new LegacyModeStage(
            $options->mapping,
            new DibiLegacyModeCatalogue($this->db),
            new ObservedSettings(StandardSettings::schema()),
        );
    }
}
