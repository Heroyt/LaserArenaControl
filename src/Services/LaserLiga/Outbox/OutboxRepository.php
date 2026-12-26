<?php

declare(strict_types=1);

namespace App\Services\LaserLiga\Outbox;

use DateTimeInterface;
use Dibi\Exception;
use Dibi\Row;
use Lsr\Db\DB;

/**
 * The `liga_outbox` table: one row per thing to send, removed once LaserLiga has it. A change of the same thing while
 * its row waits (or is being sent) raises the row's revision instead of adding a row.
 */
readonly class OutboxRepository
{
    public const string TABLE = 'liga_outbox';

    /**
     * The entity changed: it is due now, with a fresh count of attempts.
     *
     * @throws Exception
     */
    public function enqueue(OutboxKind $kind, string $entity, DateTimeInterface $now): void {
        DB::query(
            'INSERT INTO %n (`kind`, `entity`, `next_attempt_at`, `created_at`) VALUES (%s, %s, %dt, %dt)
            ON DUPLICATE KEY UPDATE `revision` = `revision` + 1, `attempts` = 0, `next_attempt_at` = VALUES(`next_attempt_at`), `last_error` = NULL',
            self::TABLE,
            $kind->value,
            $entity,
            $now,
            $now,
        );
    }

    /**
     * Make sure the entity has a row; one that is already waiting keeps its backoff.
     *
     * @throws Exception
     */
    public function enqueueMissing(OutboxKind $kind, string $entity, DateTimeInterface $now): void {
        DB::query(
            'INSERT IGNORE INTO %n (`kind`, `entity`, `next_attempt_at`, `created_at`) VALUES (%s, %s, %dt, %dt)',
            self::TABLE,
            $kind->value,
            $entity,
            $now,
            $now,
        );
    }

    /**
     * @param OutboxKind|null $except Rows of this kind stay waiting
     *
     * @return list<OutboxEntry> Rows due for an attempt, the longest waiting first
     * @throws Exception
     */
    public function due(DateTimeInterface $now, int $limit, ?OutboxKind $except = null): array {
        $query = DB::select(self::TABLE, '*')->where('[next_attempt_at] <= %dt', $now);
        if ($except !== null) {
            $query->where('[kind] <> %s', $except->value);
        }
        /** @var Row[] $rows */
        $rows = $query
            ->orderBy('next_attempt_at')
            ->orderBy('id_outbox')
            ->limit($limit)
            ->fetchAll(cache: false);

        $entries = [];
        foreach ($rows as $row) {
            /** @var object{id_outbox: int, kind: string, entity: string, revision: int, attempts: int} $row */
            $entries[] = new OutboxEntry(
                $row->id_outbox,
                OutboxKind::from($row->kind),
                $row->entity,
                $row->revision,
                $row->attempts,
            );
        }

        return $entries;
    }

    /**
     * Remove the row, unless the entity changed again since it was read.
     *
     * @return bool Whether the sent revision was the current one
     * @throws Exception
     */
    public function delivered(OutboxEntry $entry): bool {
        return DB::delete(self::TABLE, ['[id_outbox] = %i AND [revision] = %i', $entry->id, $entry->revision]) > 0;
    }

    /**
     * @throws Exception
     */
    public function failed(OutboxEntry $entry, string $error, DateTimeInterface $nextAttempt): void {
        DB::update(
            self::TABLE,
            [
                'attempts'        => $entry->attempts + 1,
                'next_attempt_at' => $nextAttempt,
                'last_error'      => mb_substr($error, 0, 500),
            ],
            ['[id_outbox] = %i AND [revision] = %i', $entry->id, $entry->revision],
        );
    }

    /**
     * @throws Exception
     */
    public function status(): OutboxStatus {
        /** @var object{pending: int, failing: int|string|null, oldest: DateTimeInterface|null} $row */
        $row = DB::select(self::TABLE, 'COUNT(*) AS [pending], SUM([attempts] > 0) AS [failing], MIN([created_at]) AS [oldest]')
            ->fetch(cache: false);

        return new OutboxStatus((int) $row->pending, (int) $row->failing, $row->oldest);
    }
}
