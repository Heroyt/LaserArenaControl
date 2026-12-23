<?php

declare(strict_types=1);

namespace App\Game\Application;

use App\Game\Infrastructure\DibiGameRepository;
use App\Game\Infrastructure\DibiGameSnapshots;
use App\Game\Infrastructure\DibiGameWriter;
use App\Game\Infrastructure\DibiLegacyGameSource;
use App\Game\Infrastructure\DibiLegacyIdMap;
use App\Game\Infrastructure\DibiLegacyModeCatalogue;
use App\Game\Infrastructure\DryRunGameWriter;
use App\Game\Infrastructure\EachMappedGame;
use App\Game\Infrastructure\LacLegacyMetaDecoder;
use App\Game\Infrastructure\LegacyRegressionModels;
use App\Game\Infrastructure\QueryRows;
use App\Game\Infrastructure\SnapshotComparison;
use App\Game\Infrastructure\UnifiedColumnLimits;
use App\Game\Infrastructure\UnifiedNotNullColumns;
use App\Game\Infrastructure\UnstorableGames;
use App\GameModels\Tools\Lasermaxx\RegressionStatCalculator;
use Closure;
use Dibi\Exception;
use Lsr\Db\Connection;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\LegacyGameMapper;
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
 */
final readonly class GameMigration
{
    public function __construct(
        private Connection               $db,
        private DibiGameRepository       $games,
        private DibiGameSnapshots        $snapshots,
        private RegressionStatCalculator $regression,
    ) {
    }

    /** The same migration over another connection, for the runs that must only read. */
    public function on(Connection $db): self {
        return new self($db, new DibiGameRepository($db), new DibiGameSnapshots($db), $this->regression);
    }

    /**
     * The games after the last migrated one; a run that stopped continues after its last batch.
     *
     * @param int|null $limit Stop after this many games
     */
    public function backfill(System $system, GameMigrationOptions $options, ?int $limit = null): GameMigrationResult {
        return $this->run($options, static fn (LegacyMigrator $migrator): MigrationReport => $migrator->migrateNew($system, $limit));
    }

    /**
     * Read the legacy games again: a migrated one is updated, a missing one is added.
     *
     * @param list<int> $legacyIds
     */
    public function refresh(System $system, GameMigrationOptions $options, array $legacyIds): GameMigrationResult {
        return $this->run($options, static fn (LegacyMigrator $migrator): MigrationReport => $migrator->refresh($system, $legacyIds));
    }

    /**
     * Migrated games whose legacy row changed since: imported again (the time of the result file or the end of the game
     * in its header changed), another group, or sent to LaserLiga. A change of the scores or players alone, made without
     * an import, is not seen; a refresh takes it over.
     *
     * @return list<int> Legacy ids
     * @throws Exception
     */
    public function changedGames(System $system): array {
        $rows = QueryRows::fetch(
            $this->db,
            "SELECT [g.id_game] FROM %n [g]
             JOIN [game_legacy_ids] [m] ON [m.entity] = 'game' AND [m.system] = %s AND [m.legacy_id] = [g.id_game]
             JOIN [games] [u] ON [u.id] = [m.id]
             WHERE NOT ([g.import_time] <=> [u.import_time]) OR NOT ([g.file_time] <=> [u.file_time])
                OR NOT ([g.id_group] <=> [u.group_id])
                OR ([g.sync] = 1 AND [g.import_time] IS NOT NULL) <> ([u.synced_at] IS NOT NULL)
             ORDER BY [g.id_game]",
            $system->value . '_games',
            $system->value,
        );

        return array_map(static fn ($row): int => $row->int('id_game'), $rows);
    }

    /**
     * Games the backfill passed by: not migrated, though a later one is (left out then and repaired since, or imported
     * after a later one).
     *
     * @return list<int> Legacy ids
     * @throws Exception
     */
    public function passedGames(System $system): array {
        $rows = QueryRows::fetch(
            $this->db,
            "SELECT [g.id_game] FROM %n [g]
             LEFT JOIN [game_legacy_ids] [m] ON [m.entity] = 'game' AND [m.system] = %s AND [m.legacy_id] = [g.id_game]
             WHERE [m.id] IS NULL
                AND [g.id_game] < (SELECT MAX([legacy_id]) FROM [game_legacy_ids] WHERE [entity] = 'game' AND [system] = %s)
             ORDER BY [g.id_game]",
            $system->value . '_games',
            $system->value,
            $system->value,
        );

        return array_map(static fn ($row): int => $row->int('id_game'), $rows);
    }

    /**
     * @return list<int> Ids of every legacy game of the system
     * @throws Exception
     */
    public function legacyGames(System $system): array {
        $rows = QueryRows::fetch($this->db, 'SELECT [id_game] FROM %n ORDER BY [id_game]', $system->value . '_games');

        return array_map(static fn ($row): int => $row->int('id_game'), $rows);
    }

    /** Migrated games whose legacy row is gone; the migration never removes them. */
    public function orphans(System $system): int {
        $count = $this->db->query(
            "SELECT COUNT(*) FROM [game_legacy_ids] [m] LEFT JOIN %n [g] ON [g.id_game] = [m.legacy_id]
             WHERE [m.entity] = 'game' AND [m.system] = %s AND [g.id_game] IS NULL",
            $system->value . '_games',
            $system->value,
        )->fetchSingle();

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Compare every legacy game and its snapshot with what is stored for it.
     *
     * @return array{VerificationReport, list<string>} The games, and the ones whose snapshot differs
     */
    public function verify(System $system, GameMigrationOptions $options): array {
        $ids = new DibiLegacyIdMap($this->db);
        $snapshots = new SnapshotComparison($this->snapshots);
        $verifier = new MigrationVerifier(
            new DibiLegacyGameSource($this->db),
            LegacyGameMapper::lasermaxx(),
            $ids,
            $this->games,
            $this->context($ids, $options),
            UnifiedNotNullColumns::fromNeon(ROOT . 'vendor/lsr/lg-domain/migrations.neon'),
            [...$this->heartbeat($options), $this->modeStage($options), $snapshots],
        );
        $report = $verifier->verify($system, batchSize: $options->batch);

        return [$report, $snapshots->differing];
    }

    /**
     * @param Closure(LegacyMigrator): MigrationReport $migrate
     */
    private function run(GameMigrationOptions $options, Closure $migrate): GameMigrationResult {
        $ids = new DibiLegacyIdMap($this->db);
        $models = new LegacyRegressionModels($this->regression);
        $unstorable = new UnstorableGames(UnifiedColumnLimits::fromNeon(ROOT . 'vendor/lsr/lg-domain/migrations.neon'));
        $migrator = new LegacyMigrator(
            new DibiLegacyGameSource($this->db),
            LegacyGameMapper::lasermaxx(),
            $ids,
            $options->write
                ? new DibiGameWriter(
                    $this->db,
                    $this->games,
                    $this->snapshots,
                    $ids,
                    $unstorable,
                    $options->heartbeat ?? static function (): void {
                    },
                )
                : new DryRunGameWriter($this->db, $unstorable, $options->dryRunCodes),
            $this->context($ids, $options),
            [...$this->heartbeat($options), $models, new RecalculationStage(new SkillCalculator($models)), $this->modeStage($options)],
            $options->batch,
        );

        $report = $migrate($migrator);
        // The library counts what it gave the writer as written
        $report->updated -= $unstorable->updates;
        $report->inserted -= count($unstorable->messages) - $unstorable->updates;

        return new GameMigrationResult($report, $unstorable->messages);
    }

    /** @return list<EachMappedGame> */
    private function heartbeat(GameMigrationOptions $options): array {
        return $options->heartbeat === null ? [] : [new EachMappedGame($options->heartbeat)];
    }

    private function context(DibiLegacyIdMap $ids, GameMigrationOptions $options): MappingContext {
        return new MappingContext($ids, new LacLegacyMetaDecoder(), deathOwn: $options->deathOwn);
    }

    private function modeStage(GameMigrationOptions $options): LegacyModeStage {
        return new LegacyModeStage(
            $options->mapping,
            new DibiLegacyModeCatalogue($this->db),
            new ObservedSettings(StandardSettings::schema()),
        );
    }
}
