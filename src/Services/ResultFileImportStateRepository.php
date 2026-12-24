<?php

declare(strict_types=1);

namespace App\Services;

use App\DataObjects\Import\ResultFileImportState;
use App\DataObjects\Import\ResultFileImportStatus;
use App\DataObjects\Import\ResultFileVersion;
use DateTimeImmutable;
use DateTimeInterface;
use Dibi\Exception;
use Lsr\Db\DB;
use RuntimeException;

readonly class ResultFileImportStateRepository
{
    public const string TABLE = 'result_file_imports';
    /**
     * Tries after which {@see self::findDue()} leaves a row alone: every claim and every start of an import counts, so
     * an import that keeps failing is tried about five more times.
     */
    public const int MAX_ATTEMPTS = 10;
    /** Statuses of a version that is not done; only such a row holds a content. */
    private const array UNFINISHED = [
        ResultFileImportStatus::SEEN->value,
        ResultFileImportStatus::QUEUED->value,
        ResultFileImportStatus::PROCESSING->value,
        ResultFileImportStatus::LOADED->value,
        ResultFileImportStatus::STARTED->value,
        ResultFileImportStatus::FAILED->value,
    ];

    /**
     * @throws Exception
     */
    public function findByPath(string $path): ?ResultFileImportState {
        return $this->findByPathHash($this->pathHash($path));
    }

    /**
     * @throws Exception
     */
    public function findByPathHash(string $pathHash): ?ResultFileImportState {
        $row = DB::select(self::TABLE, '*')
            ->where('[path_hash] = %s', $pathHash)
            ->fetch(cache: false);

        return $row === null ? null : ResultFileImportState::fromRow($row);
    }

    /**
     * A file of the system with this content that was imported or read and skipped, whatever its path.
     *
     * @throws Exception
     */
    public function findDoneByContentHash(string $system, string $contentHash): ?ResultFileImportState {
        $row = DB::select(self::TABLE, '*')
            ->where(
                '[seen_hash] = %s AND [system] = %s AND [status] IN %in',
                $contentHash,
                $system,
                [ResultFileImportStatus::IMPORTED->value, ResultFileImportStatus::SKIPPED->value],
            )
            ->orderBy('id_result_file_import')
            ->fetch(cache: false);

        return $row === null ? null : ResultFileImportState::fromRow($row);
    }

    private function pathHash(string $path): string {
        $realPath = realpath($path);
        return sha1($realPath === false ? $path : $realPath);
    }

    /**
     * @param string|null $content Bytes of a file that may not be readable at the version's path (an upload of the
     *                             agent), kept until the version is done so that its import can be tried again
     *
     * @throws Exception
     */
    public function saveSeen(
        ResultFileVersion      $version,
        string                 $system,
        ResultFileImportStatus $status = ResultFileImportStatus::SEEN,
        ?DateTimeInterface     $queuedAt = null,
        ?string                $content = null,
    ): ResultFileImportState {
        $data = [
            'path' => $version->path,
            'path_hash' => $version->pathHash,
            'system' => $system,
            'seen_mtime' => $version->mtime,
            'seen_size' => $version->size,
            'seen_hash' => $version->contentHash,
            'seen_version' => $version->version,
            'queued_at' => $queuedAt,
            'processing_version' => null,
            'processing_started_at' => null,
            'status' => $status->value,
            'attempts' => 0,
            'last_error' => null,
            'retry_at' => null,
            'content' => $content,
        ];

        $this->upsert($data);

        $saved = $this->findByPathHash($version->pathHash);
        if ($saved === null) {
            throw new RuntimeException('Failed to load saved result file import state.');
        }

        return $saved;
    }

    /**
     * Rows that nothing else would bring back:
     *  - a version read as loaded or started whose game-over time (`retry_at`) has passed;
     *  - a version with stored content (see {@see self::saveSeen()}) whose import was lost, cut off or failed: queued
     *    or failed and queued `$queuedTtl` seconds ago, or processing for `$processingTtl` seconds. A TTL of 0 or less
     *    turns its case off.
     *
     * @return list<ResultFileImportState>
     * @throws Exception
     */
    public function findDue(DateTimeImmutable $now, int $queuedTtl, int $processingTtl): array {
        $rows = DB::select(self::TABLE, '*')
            ->where(
                '[status] IN %in AND [attempts] < %i AND ([processed_version] IS NULL OR [processed_version] <> [seen_version])',
                self::UNFINISHED,
                self::MAX_ATTEMPTS,
            )
            ->where(
                '(([status] IN %in AND [retry_at] <= %dt)
                    OR ([content] IS NOT NULL AND [status] IN %in AND [queued_at] <= %dt AND %b)
                    OR ([content] IS NOT NULL AND [status] = %s AND [processing_started_at] <= %dt AND %b))',
                [ResultFileImportStatus::LOADED->value, ResultFileImportStatus::STARTED->value],
                $now,
                [
                    ResultFileImportStatus::SEEN->value,
                    ResultFileImportStatus::QUEUED->value,
                    ResultFileImportStatus::FAILED->value,
                ],
                $now->modify('-' . max(0, $queuedTtl) . ' seconds'),
                $queuedTtl > 0,
                ResultFileImportStatus::PROCESSING->value,
                $now->modify('-' . max(0, $processingTtl) . ' seconds'),
                $processingTtl > 0,
            )
            ->orderBy('queued_at')
            ->fetchAll(cache: false);

        return array_values(array_map(ResultFileImportState::fromRow(...), $rows));
    }

    /**
     * Uploads whose content is still kept (see {@see self::saveSeen()}).
     *
     * @param string $file File name, or the whole stored path
     *
     * @return list<ResultFileImportState>
     * @throws Exception
     */
    public function findWithContent(string $file): array {
        $rows = DB::select(self::TABLE, '*')
            ->where(
                '[status] IN %in AND [content] IS NOT NULL AND ([path] = %s OR [path] LIKE %~like)',
                self::UNFINISHED,
                $file,
                '/' . $file,
            )
            ->orderBy('path')
            ->fetchAll(cache: false);

        return array_values(array_map(ResultFileImportState::fromRow(...), $rows));
    }

    /**
     * Remove the stored content of the versions last queued or tried before the time. The rows stay; without a content
     * nothing tries an upload again.
     *
     * @return int Rows whose content was removed
     * @throws Exception
     */
    public function removeContent(DateTimeInterface $before): int {
        return DB::getConnection()->update(
            self::TABLE,
            // Not a change of the import: `updated_at` stays.
            ['content' => null, 'retry_at' => null, 'updated_at%sql' => 'updated_at'],
            ['status IN %in AND queued_at <= %dt AND content IS NOT NULL', self::UNFINISHED, $before],
        );
    }

    /**
     * Queue a row of {@see self::findDue()} again. False when the row changed since it was read: somebody else has it.
     *
     * @throws Exception
     */
    public function claim(ResultFileImportState $state, DateTimeInterface $now): bool {
        return DB::update(
            self::TABLE,
            [
                'status' => ResultFileImportStatus::QUEUED->value,
                'queued_at' => $now,
                'processing_version' => null,
                'processing_started_at' => null,
                'retry_at' => null,
                'attempts%sql' => 'attempts + 1',
            ],
            [
                'path_hash = %s AND seen_version = %s AND status = %s AND attempts = %i',
                $state->pathHash,
                $state->seenVersion,
                $state->status->value,
                $state->attempts,
            ],
        ) > 0;
    }

    /**
     * Files that are not imported yet and were touched in the last day, counted by status (queued, processing, failed).
     *
     * @return array<string, int>
     * @throws Exception
     */
    public function countUnfinished(): array {
        /** @var array<string, int> $counts */
        $counts = DB::query(
            'SELECT [status], COUNT(*) AS [files] FROM %n
             WHERE [status] IN %in AND COALESCE([updated_at], [created_at]) >= NOW() - INTERVAL 1 DAY GROUP BY [status]',
            self::TABLE,
            [
                ResultFileImportStatus::QUEUED->value,
                ResultFileImportStatus::PROCESSING->value,
                ResultFileImportStatus::FAILED->value,
            ],
        )->fetchPairs('status', 'files');

        return $counts;
    }

    /**
     * @param array<string, mixed> $data
     * @throws Exception
     */
    private function upsert(array $data): void {
        $columns = array_keys($data);
        $placeholders = array_map([$this, 'placeholder'], $data);
        if (isset($data['content'])) {
            // The file is not necessarily UTF-8.
            $placeholders['content'] = '%bin';
        }
        $updates = [];
        foreach ($columns as $column) {
            if ($column === 'path_hash') {
                continue;
            }
            $updates[] = sprintf('`%s` = VALUES(`%s`)', $column, $column);
        }

        DB::query(
            sprintf(
                'INSERT INTO %%n (`%s`) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
                implode('`, `', $columns),
                implode(', ', $placeholders),
                implode(', ', $updates),
            ),
            self::TABLE,
            ...array_values($data),
        );
    }

    private function placeholder(mixed $value): string {
        return match (true) {
            is_int($value) => '%i',
            is_bool($value) => '%i',
            is_float($value) => '%f',
            $value instanceof DateTimeInterface => '%dt',
            default => '%s',
        };
    }

    /**
     * An import starts. `queued_at` moves with it: it says when the version was last queued or tried, which the retries
     * and {@see self::removeContent()} count from.
     *
     * @throws Exception
     */
    public function markProcessing(ResultFileVersion $version, DateTimeInterface $now): bool {
        return DB::update(
            self::TABLE,
            [
                'status' => ResultFileImportStatus::PROCESSING->value,
                'processing_version' => $version->version,
                'processing_started_at' => $now,
                'queued_at' => $now,
                'attempts%sql' => 'attempts + 1',
                'last_error' => null,
            ],
            ['path_hash = %s AND seen_version = %s', $version->pathHash, $version->version],
        ) > 0;
    }

    /**
     * @throws Exception
     */
    public function markImported(
        ResultFileVersion $version,
        DateTimeInterface $now,
        ?string           $gameCode = null,
        string            $event = 'imported',
    ): bool {
        return $this->markCompleted(
            $version,
            ResultFileImportStatus::IMPORTED,
            $now,
            gameCode: $gameCode,
            event: $event,
            processedHash: $version->contentHash,
        );
    }

    /**
     * @throws Exception
     */
    private function markCompleted(
        ResultFileVersion      $version,
        ResultFileImportStatus $status,
        DateTimeInterface      $now,
        ?string                $gameCode = null,
        ?string                $event = null,
        ?string                $processedHash = null,
        ?string                $reason = null,
    ): bool {
        return DB::update(
            self::TABLE,
            [
                'status' => $status->value,
                'processing_version' => null,
                'processing_started_at' => null,
                'processed_version' => $version->version,
                'processed_hash' => $processedHash,
                'processed_at' => $now,
                'last_game_code' => $gameCode,
                'last_event' => $event,
                'last_error' => $reason,
                'retry_at' => null,
                'content' => null,
            ],
            ['path_hash = %s AND seen_version = %s', $version->pathHash, $version->version],
        ) > 0;
    }

    /**
     * @throws Exception
     */
    public function markSkipped(
        ResultFileVersion $version,
        DateTimeInterface $now,
        string            $event = 'skipped',
        ?string           $reason = null,
    ): bool {
        return $this->markCompleted($version, ResultFileImportStatus::SKIPPED, $now, event: $event, reason: $reason);
    }

    /**
     * @param DateTimeInterface|null $retryAt When to read this version again: the end of the game-over time of a result
     *                                        that is final already
     *
     * @throws Exception
     */
    public function markLoaded(ResultFileVersion $version, DateTimeInterface $now, ?DateTimeInterface $retryAt = null): bool {
        return $this->markActive($version, ResultFileImportStatus::LOADED, $now, 'game-loaded', $retryAt);
    }

    /**
     * @param DateTimeInterface|null $retryAt See {@see self::markLoaded()}
     *
     * @throws Exception
     */
    public function markStarted(ResultFileVersion $version, DateTimeInterface $now, ?DateTimeInterface $retryAt = null): bool {
        return $this->markActive($version, ResultFileImportStatus::STARTED, $now, 'game-started', $retryAt);
    }

    /**
     * @throws Exception
     */
    private function markActive(
        ResultFileVersion      $version,
        ResultFileImportStatus $status,
        DateTimeInterface      $now,
        string                 $event,
        ?DateTimeInterface     $retryAt,
    ): bool {
        return DB::update(
            self::TABLE,
            [
                'status' => $status->value,
                'queued_at' => $now,
                'processing_version' => null,
                'processing_started_at' => null,
                'processed_version' => null,
                'processed_hash' => null,
                'processed_at' => null,
                'last_game_code' => null,
                'last_event' => $event,
                'last_error' => null,
                'retry_at' => $retryAt,
            ],
            ['path_hash = %s AND seen_version = %s', $version->pathHash, $version->version],
        ) > 0;
    }

    /**
     * @throws Exception
     */
    public function markStale(ResultFileVersion $version, DateTimeInterface $now): bool {
        return $this->markCompleted($version, ResultFileImportStatus::STALE, $now, event: 'stale');
    }

    /**
     * Fail the version only while it is still waiting (`queued`): a row that has meanwhile been imported, or taken by a
     * newer version, is left as it is.
     *
     * @throws Exception
     */
    public function markFailedIfQueued(ResultFileVersion $version, string $error): bool {
        return DB::update(
            self::TABLE,
            [
                'status' => ResultFileImportStatus::FAILED->value,
                'processing_version' => null,
                'processing_started_at' => null,
                'last_error' => mb_substr($error, 0, 1000),
                'retry_at' => null,
            ],
            [
                'path_hash = %s AND seen_version = %s AND status = %s',
                $version->pathHash,
                $version->version,
                ResultFileImportStatus::QUEUED->value,
            ],
        ) > 0;
    }

    /**
     * @throws Exception
     */
    public function markFailed(ResultFileVersion $version, string $error): bool {
        return DB::update(
            self::TABLE,
            [
                'status' => ResultFileImportStatus::FAILED->value,
                'processing_version' => null,
                'processing_started_at' => null,
                'last_error' => mb_substr($error, 0, 1000),
                'retry_at' => null,
            ],
            ['path_hash = %s AND seen_version = %s', $version->pathHash, $version->version],
        ) > 0;
    }
}
