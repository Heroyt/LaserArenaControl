<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Dibi\Exception;
use JsonException;
use Lsr\Db\Connection;
use Lsr\LgDomain\Mode\SettingsSnapshot;

/**
 * The settings of a load, from the load until its result file is imported (`mode_load_snapshots`, LAC's own table: a
 * load has no row in `games` yet). `game_snapshots` holds them once there is a game. Nothing reads them from the import
 * yet, so a row goes away by age.
 */
final readonly class DibiLoadSnapshots
{
    public function __construct(private Connection $db) {
    }

    /**
     * @throws Exception
     * @throws JsonException
     */
    public function record(string $loadId, SettingsSnapshot $snapshot): void {
        $json = json_encode($snapshot->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->db->query(
            'INSERT INTO [mode_load_snapshots] %v ON DUPLICATE KEY UPDATE [snapshot] = %s',
            ['load_id' => $loadId, 'snapshot' => $json],
            $json,
        );
    }

    /**
     * Drop the loads older than the given days: of games never played, or imported long ago.
     *
     * @throws Exception
     */
    public function removeOlderThan(int $days): void {
        // Both times are the database's own
        $this->db->query('DELETE FROM [mode_load_snapshots] WHERE [created_at] < NOW() - INTERVAL %i DAY', $days);
    }

    /**
     * @throws Exception
     * @throws JsonException
     */
    public function find(string $loadId): ?SettingsSnapshot {
        $rows = QueryRows::fetch($this->db, 'SELECT [snapshot] FROM [mode_load_snapshots] WHERE [load_id] = %s', $loadId);
        if ( ! isset($rows[0])) {
            return null;
        }
        /** @var array<array-key, mixed> $data */
        $data = json_decode($rows[0]->string('snapshot'), true, 512, JSON_THROW_ON_ERROR);

        return SettingsSnapshot::fromArray($data);
    }
}
