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
     * The numbers of games as they are now: stored over what a game had. A game without one, or with one no mode has,
     * loses the stored one.
     *
     * @param array<int,int|null> $numbers Legacy mode number by unified game id
     *
     * @throws Exception
     */
    public function store(array $numbers): void {
        if ($numbers === []) {
            return;
        }
        $given = array_values(array_unique(array_filter($numbers, static fn (?int $number): bool => $number !== null)));
        $modes = [];
        if ($given !== []) {
            foreach (QueryRows::fetch($this->db, 'SELECT [id_mode] FROM [game_modes] WHERE [id_mode] IN %in', $given) as $row) {
                $modes[$row->int('id_mode')] = true;
            }
        }
        $games = $stored = $without = [];
        foreach ($numbers as $game => $number) {
            if ($number !== null && isset($modes[$number])) {
                $games[] = $game;
                $stored[] = $number;
            } else {
                $without[] = $game;
            }
        }
        if ($games !== []) {
            $this->db->query(
                'INSERT INTO [game_legacy_modes] %m ON DUPLICATE KEY UPDATE [mode_id] = VALUES([mode_id])',
                ['game_id' => $games, 'mode_id' => $stored],
            );
        }
        if ($without !== []) {
            $this->db->query('DELETE FROM [game_legacy_modes] WHERE [game_id] IN %in', $without);
        }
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
