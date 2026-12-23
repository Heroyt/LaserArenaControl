<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Dibi\Exception;
use JsonException;
use Lsr\Db\Connection;
use Lsr\LgDomain\Migration\GameSnapshotRecord;
use Lsr\LgDomain\Mode\SettingDifference;
use Lsr\LgDomain\Mode\SettingsSnapshot;

/**
 * `game_snapshots`: the settings a stored game was played with. The row hangs on the game (`games.id`) and goes with it.
 */
final readonly class DibiGameSnapshots
{
    public function __construct(private Connection $db) {
    }

    /**
     * @throws Exception
     * @throws JsonException
     */
    public function save(int $gameId, GameSnapshotRecord $record): void {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $values = [
            'preset_code' => $record->snapshot->presetCode,
            'rankable'    => $record->rankable,
            'manual'      => $record->manual,
            'snapshot'    => json_encode($record->snapshot->toArray(), $flags),
            'differences' => $record->differences === []
                ? null
                : json_encode(
                    array_map(
                        static fn (SettingDifference $difference): array => [
                            'key'      => $difference->key,
                            'expected' => $difference->expected,
                            'observed' => $difference->observed,
                        ],
                        $record->differences,
                    ),
                    $flags,
                ),
        ];
        $this->db->query(
            'INSERT INTO [game_snapshots] %v ON DUPLICATE KEY UPDATE %a',
            ['game_id' => $gameId] + $values,
            $values,
        );
    }

    /**
     * @throws Exception
     * @throws JsonException
     */
    public function find(int $gameId): ?GameSnapshotRecord {
        $rows = QueryRows::fetch($this->db, 'SELECT * FROM [game_snapshots] WHERE [game_id] = %i', $gameId);
        if ( ! isset($rows[0])) {
            return null;
        }
        $row = $rows[0];
        /** @var array<array-key, mixed> $snapshot */
        $snapshot = json_decode($row->string('snapshot'), true, 512, JSON_THROW_ON_ERROR);
        /** @var list<array{key: string, expected: bool|int|string, observed: bool|int|string}> $differences */
        $differences = json_decode($row->string('differences', '[]'), true, 512, JSON_THROW_ON_ERROR);

        return new GameSnapshotRecord(
            SettingsSnapshot::fromArray($snapshot),
            $row->bool('manual'),
            $row->bool('rankable'),
            array_map(
                static fn (array $difference): SettingDifference => new SettingDifference(
                    $difference['key'],
                    $difference['expected'],
                    $difference['observed'],
                ),
                $differences,
            ),
        );
    }
}
