<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Dibi\Exception;
use LogicException;
use Lsr\Db\Connection;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\Legacy\LegacyRow;
use Lsr\LgDomain\Migration\LegacyEntity;
use Lsr\LgDomain\Migration\LegacyIdMap;

/**
 * The legacy id map in `game_legacy_ids`. New entries are collected and written with {@see self::flush()}, inside the
 * transaction of the rows they point to; {@see self::reset()} forgets what was learned, after each batch.
 *
 * A run that writes nothing (a dry refresh, `--verify`) has no batch to reset after, so only so many looked up ids are
 * remembered; a forgotten one is read again. Entries waiting for the flush are never forgotten.
 */
final class DibiLegacyIdMap implements LegacyIdMap
{
    /** @var array<string, int|null> Looked up ids, at most {@see self::$remembered} */
    private array $known = [];

    /** @var array<string, int|null> Highest mapped legacy id by entity and system */
    private array $highest = [];

    /** @var array<string, array{entity: string, system: string, legacy_id: int, id: int}> Recorded, not written yet */
    private array $pending = [];

    /**
     * @param int<1, max> $remembered A batch of 500 games asks for about 7 000 ids
     */
    public function __construct(private readonly Connection $db, private readonly int $remembered = 50_000) {
    }

    public function find(LegacyEntity $entity, System $system, int $legacyId): ?int {
        $key = $entity->value . ':' . $system->value . ':' . $legacyId;
        if (isset($this->pending[$key])) {
            return $this->pending[$key]['id'];
        }
        if (array_key_exists($key, $this->known)) {
            return $this->known[$key];
        }
        // Legacy ids only grow: an id above the highest mapped one is new, without asking
        $highest = $this->highestLegacyId($entity, $system);
        if ($highest === null || $legacyId > $highest) {
            return null;
        }
        $id = $this->db->query(
            'SELECT [id] FROM [game_legacy_ids] WHERE [entity] = %s AND [system] = %s AND [legacy_id] = %i',
            $entity->value,
            $system->value,
            $legacyId,
        )->fetchSingle();
        if (count($this->known) >= $this->remembered) {
            $this->known = [];
        }

        return $this->known[$key] = is_numeric($id) ? (int) $id : null;
    }

    public function record(LegacyEntity $entity, System $system, int $legacyId, int $id): void {
        $known = $this->find($entity, $system, $legacyId);
        if ($known === $id) {
            return;
        }
        if ($known !== null) {
            throw new LogicException(
                'The legacy ' . $entity->value . ' ' . $system->value . '#' . $legacyId . ' is already mapped to ' . $known . '.',
            );
        }
        $this->pending[$entity->value . ':' . $system->value . ':' . $legacyId] = [
            'entity'    => $entity->value,
            'system'    => $system->value,
            'legacy_id' => $legacyId,
            'id'        => $id,
        ];
        $group = $entity->value . ':' . $system->value;
        $this->highest[$group] = max($this->highest[$group] ?? 0, $legacyId);
    }

    public function highestLegacyId(LegacyEntity $entity, System $system): ?int {
        $group = $entity->value . ':' . $system->value;
        if ( ! array_key_exists($group, $this->highest)) {
            $max = $this->db->query(
                'SELECT MAX([legacy_id]) FROM [game_legacy_ids] WHERE [entity] = %s AND [system] = %s',
                $entity->value,
                $system->value,
            )->fetchSingle();
            $this->highest[$group] = is_numeric($max) ? (int) $max : null;
        }

        return $this->highest[$group];
    }

    /**
     * The stored ids: the migrator asks only above what it has written, so none of a batch in progress is missed.
     *
     * @return list<int>
     * @throws Exception
     */
    public function mappedIds(LegacyEntity $entity, System $system, int $afterLegacyId, int $limit): array {
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [legacy_id] FROM [game_legacy_ids] WHERE [entity] = %s AND [system] = %s AND [legacy_id] > %i
             ORDER BY [legacy_id] LIMIT %i',
            $entity->value,
            $system->value,
            $afterLegacyId,
            max(1, $limit),
        );

        return array_map(static fn (LegacyRow $row): int => $row->int('legacy_id'), $rows);
    }

    /**
     * @throws Exception
     */
    public function flush(): void {
        foreach (array_chunk(array_values($this->pending), 500) as $entries) {
            $this->db->insert('game_legacy_ids', ...$entries);
        }
        // What was looked up before is out of date for these now
        $this->known = array_diff_key($this->known, $this->pending);
        $this->pending = [];
    }

    public function reset(): void {
        $this->known = $this->highest = $this->pending = [];
    }
}
