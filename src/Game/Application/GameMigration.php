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
use App\Game\Infrastructure\LacLegacyMetaDecoder;
use App\Game\Infrastructure\LegacyRegressionModels;
use App\Game\Infrastructure\QueryRows;
use App\Game\Infrastructure\UnifiedNotNullColumns;
use App\GameModels\Tools\Lasermaxx\RegressionStatCalculator;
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

    /**
     * The games after the last migrated one; a run that stopped continues after its last batch.
     *
     * @param int|null $limit Stop after this many games
     */
    public function backfill(System $system, GameMigrationOptions $options, ?int $limit = null): MigrationReport {
        return $this->migrator($options)->migrateNew($system, $limit);
    }

    /**
     * Read the legacy games again: a migrated one is updated, a missing one is added.
     *
     * @param list<int> $legacyIds
     */
    public function refresh(System $system, GameMigrationOptions $options, array $legacyIds): MigrationReport {
        return $this->migrator($options)->refresh($system, $legacyIds);
    }

    /**
     * Migrated games whose legacy row changed since: imported again, another group, or sent to LaserLiga. A change of the
     * scores or players alone is not seen; a refresh takes it over.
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
             WHERE NOT ([g.import_time] <=> [u.import_time]) OR NOT ([g.id_group] <=> [u.group_id])
                OR ([g.sync] = 1 AND [g.import_time] IS NOT NULL) <> ([u.synced_at] IS NOT NULL)
             ORDER BY [g.id_game]",
            $system->value . '_games',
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

    /** Compare every legacy game with what is stored for it. */
    public function verify(System $system, GameMigrationOptions $options): VerificationReport {
        $ids = new DibiLegacyIdMap($this->db);
        $verifier = new MigrationVerifier(
            new DibiLegacyGameSource($this->db),
            LegacyGameMapper::lasermaxx(),
            $ids,
            $this->games,
            $this->context($ids, $options),
            UnifiedNotNullColumns::fromNeon(ROOT . 'vendor/lsr/lg-domain/migrations.neon'),
            [$this->modeStage($options)],
        );

        return $verifier->verify($system, batchSize: $options->batch);
    }

    private function migrator(GameMigrationOptions $options): LegacyMigrator {
        $ids = new DibiLegacyIdMap($this->db);
        $models = new LegacyRegressionModels($this->regression);

        return new LegacyMigrator(
            new DibiLegacyGameSource($this->db),
            LegacyGameMapper::lasermaxx(),
            $ids,
            $options->write
                ? new DibiGameWriter($this->db, $this->games, $this->snapshots, $ids)
                : new DryRunGameWriter($this->db),
            $this->context($ids, $options),
            [$models, new RecalculationStage(new SkillCalculator($models)), $this->modeStage($options)],
            $options->batch,
        );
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
