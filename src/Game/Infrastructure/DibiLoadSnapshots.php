<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use DateTimeImmutable;
use Dibi\Exception;
use InvalidArgumentException;
use JsonException;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Mode\SettingsSnapshot;

/**
 * The settings of a load, from the load until its result file is imported (`mode_load_snapshots`, LAC's own table: a
 * load has no row in `games` yet). `game_snapshots` holds them once there is a game: the import into the unified tables
 * moves them there. The legacy import does not, so there a load a game was played from stays.
 */
final readonly class DibiLoadSnapshots
{
    public function __construct(private Connection $db, private LacLegacyMetaDecoder $meta = new LacLegacyMetaDecoder()) {
    }

    /**
     * The id of a load, from the meta data the load file carries and the result file gives back.
     *
     * @param array<array-key, mixed> $meta
     */
    public static function loadId(array $meta): ?string {
        $hash = $meta['hash'] ?? null;
        $time = $meta['loadTime'] ?? null;

        return is_string($hash) && $hash !== '' && is_numeric($time) ? $hash . '-' . (int) $time : null;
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
     * Drop the loads older than the given days that no imported game was played from, matched as the import will: by the
     * load id in the meta data of the game. A load with a game of the legacy tables stays, with the code of the game;
     * the import into the unified tables has moved its loads away already.
     *
     * A played load is dropped too when its game cannot be matched: the console's clock is more than a day behind (the
     * game starts before the search does), or the import did not take the meta data of the load (the roster changed and
     * the game started more than 5 minutes after the load).
     *
     * @return int Loads dropped
     * @throws Exception
     */
    public function removeUnplayed(int $days): int {
        // Both times are the database's own
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [load_id] FROM [mode_load_snapshots] WHERE [game_code] IS NULL AND [created_at] < NOW() - INTERVAL %i DAY',
            $days,
        );
        if ($rows === []) {
            return 0;
        }
        $unplayed = [];
        $firstLoad = PHP_INT_MAX;
        foreach ($rows as $row) {
            $loadId = $row->string('load_id');
            $unplayed[$loadId] = true;
            $firstLoad = min($firstLoad, (int) substr($loadId, (int) strrpos($loadId, '-') + 1));
        }

        // A game starts after its load; the day of margin covers any time zone
        $from = new DateTimeImmutable('@' . ($firstLoad - 86400));
        foreach (['evo5_games', 'evo6_games'] as $table) {
            $games = QueryRows::fetch(
                $this->db,
                'SELECT [code], [meta] FROM %n WHERE [start] >= %dt AND [meta] IS NOT NULL',
                $table,
                $from,
            );
            foreach ($games as $game) {
                try {
                    $loadId = self::loadId($this->meta->decode($game->string('meta')));
                } catch (InvalidArgumentException) {
                    continue;
                }
                if ($loadId !== null && isset($unplayed[$loadId])) {
                    $this->db->update('mode_load_snapshots', ['game_code' => $game->string('code')], ['[load_id] = %s', $loadId]);
                    unset($unplayed[$loadId]);
                }
            }
        }
        if ($unplayed !== []) {
            $this->db->delete('mode_load_snapshots', ['[load_id] IN %in', array_keys($unplayed)]);
        }

        return count($unplayed);
    }

    /**
     * Once the snapshot of the load is stored with its game.
     *
     * @throws Exception
     */
    public function forget(string $loadId): void {
        $this->db->delete('mode_load_snapshots', ['[load_id] = %s', $loadId]);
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
