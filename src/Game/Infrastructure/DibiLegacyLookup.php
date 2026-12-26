<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use App\Arena\Tables\Services\TableGameLinks;
use App\Game\Application\Query\LegacyLookup;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;

final readonly class DibiLegacyLookup implements LegacyLookup
{
    public function __construct(private Connection $db) {
    }

    public function legacyIds(array $gameIds, array $teamIds, array $playerIds): array {
        $ids = ['game' => [], 'team' => [], 'player' => []];
        $conditions = [];
        foreach (['game' => $gameIds, 'team' => $teamIds, 'player' => $playerIds] as $entity => $entityIds) {
            if ($entityIds !== []) {
                $conditions[] = ['[entity] = %s AND [id] IN %in', $entity, $entityIds];
            }
        }
        if ($conditions === []) {
            return $ids;
        }
        $rows = QueryRows::fetch($this->db, 'SELECT [entity], [id], [legacy_id] FROM [game_legacy_ids] WHERE %or', $conditions);
        foreach ($rows as $row) {
            $ids[$row->string('entity')][$row->int('id')] = $row->int('legacy_id');
        }

        /** @var array{game:array<int,int>,team:array<int,int>,player:array<int,int>} $ids */
        return $ids;
    }

    public function tableIds(array $codes): array {
        if ($codes === []) {
            return [];
        }
        $tables = [];
        $rows = QueryRows::fetch($this->db, 'SELECT [code], [id_table] FROM %n WHERE [code] IN %in', TableGameLinks::TABLE, $codes);
        foreach ($rows as $row) {
            $tables[$row->string('code')] = $row->int('id_table');
        }

        return $tables;
    }
}
