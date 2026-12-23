<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use DateTimeInterface;
use Dibi\Exception;
use Lsr\Db\Connection;
use Lsr\LgDomain\Migration\Legacy\LegacyRow;

/**
 * Uncached reads of the unified tables as typed rows: the repositories read what is stored now.
 */
final class QueryRows
{
    /**
     * @return list<LegacyRow>
     * @throws Exception
     */
    public static function fetch(Connection $db, string $sql, mixed ...$args): array {
        $rows = [];
        foreach ($db->query($sql, ...$args)->fetchAll() as $row) {
            $values = [];
            foreach ($row->toArray() as $column => $value) {
                /** @var scalar|DateTimeInterface|null $value */
                $values[(string) $column] = $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value;
            }
            $rows[] = new LegacyRow($values);
        }

        return $rows;
    }
}
