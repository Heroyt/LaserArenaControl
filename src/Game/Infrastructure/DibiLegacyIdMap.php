<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Dibi\Exception;
use LogicException;
use Lsr\Db\Connection;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\LegacyEntity;
use Lsr\LgDomain\Migration\LegacyIdMap;

/**
 * The legacy id map in `game_legacy_ids`. New entries are collected and written with {@see self::flush()}, inside the
 * transaction of the rows they point to; {@see self::reset()} forgets what was learned, after each batch.
 */
final class DibiLegacyIdMap implements LegacyIdMap
{
    /** @var array<string, int|null> Looked up and recorded ids */
    private array $known = [];

    /** @var array<string, int|null> Highest mapped legacy id by entity and system */
    private array $highest = [];

    /** @var list<array{entity: string, system: string, legacy_id: int, id: int}> */
    private array $pending = [];

    public function __construct(private readonly Connection $db) {
    }

    public function find(LegacyEntity $entity, System $system, int $legacyId): ?int {
        $key = $entity->value . ':' . $system->value . ':' . $legacyId;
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
        $this->pending[] = ['entity' => $entity->value, 'system' => $system->value, 'legacy_id' => $legacyId, 'id' => $id];
        $this->known[$entity->value . ':' . $system->value . ':' . $legacyId] = $id;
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
     * @throws Exception
     */
    public function flush(): void {
        foreach (array_chunk($this->pending, 500) as $entries) {
            $this->db->insert('game_legacy_ids', ...$entries);
        }
        $this->pending = [];
    }

    public function reset(): void {
        $this->known = $this->highest = $this->pending = [];
    }
}
