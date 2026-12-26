<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Dibi\Exception;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Game\System;

/**
 * The legacy mode numbers (`game_modes.id_mode`) LAC keeps beside the unified games, in `game_legacy_modes`: the screens
 * and LaserLiga's format name a mode by it until the mode catalogue exists.
 */
final readonly class DibiModeNumbers
{
    public function __construct(private Connection $db) {
    }

    /**
     * Give every migrated game of the system the number its legacy game has, unless it has one. One statement for all of
     * them, so that a run that stopped, and games migrated before the numbers were kept, are completed by the next one.
     *
     * @param array<int,int> $takenOver Numbers of games whose own is empty, taken from a second copy, by legacy id
     *
     * @throws Exception
     */
    public function copy(System $system, array $takenOver = []): void {
        $this->db->query(
            "INSERT IGNORE INTO [game_legacy_modes] ([game_id], [mode_id])
             SELECT [m.id], [g.id_mode] FROM %n [g]
             JOIN [game_legacy_ids] [m] ON [m.entity] = 'game' AND [m.system] = %s AND [m.legacy_id] = [g.id_game]
             JOIN [game_modes] [mode] ON [mode.id_mode] = [g.id_mode]",
            $system->value . '_games',
            $system->value,
        );
        foreach ($takenOver as $legacyId => $mode) {
            $this->db->query(
                "INSERT IGNORE INTO [game_legacy_modes] ([game_id], [mode_id])
                 SELECT [id], %i FROM [game_legacy_ids] WHERE [entity] = 'game' AND [system] = %s AND [legacy_id] = %i",
                $mode,
                $system->value,
                $legacyId,
            );
        }
    }

    /**
     * Before the legacy games are read again: {@see copy()} leaves a stored number as it is.
     *
     * @param non-empty-list<int> $legacyIds
     *
     * @throws Exception
     */
    public function forget(System $system, array $legacyIds): void {
        $this->db->query(
            "DELETE [n] FROM [game_legacy_modes] [n]
             JOIN [game_legacy_ids] [m] ON [m.entity] = 'game' AND [m.system] = %s AND [m.id] = [n.game_id]
             WHERE [m.legacy_id] IN %in",
            $system->value,
            $legacyIds,
        );
    }

    /**
     * @return array<int,int> The stored numbers of the system's migrated games, by legacy id
     * @throws Exception
     */
    public function byLegacyId(System $system): array {
        $numbers = [];
        $rows = QueryRows::fetch(
            $this->db,
            "SELECT [m.legacy_id], [n.mode_id] FROM [game_legacy_ids] [m]
             JOIN [game_legacy_modes] [n] ON [n.game_id] = [m.id]
             WHERE [m.entity] = 'game' AND [m.system] = %s",
            $system->value,
        );
        foreach ($rows as $row) {
            $numbers[$row->int('legacy_id')] = $row->int('mode_id');
        }

        return $numbers;
    }
}
