<?php

declare(strict_types=1);

namespace App\Agent\Results;

use App\Agent\AgentSystems;
use App\CQRS\Commands\ImportResultFileCommand;
use App\DataObjects\Import\QueuedResultFileImport;
use App\DataObjects\Import\ResultFileImportState;
use App\DataObjects\Import\ResultFileImportStatus;
use App\Devices\Device;
use App\Services\ResultFileImportStateRepository;
use App\Services\ResultFileVersionFactory;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * The result upload of the agent (LAC-34, AG-14): the file arrives in the request instead of through the results
 * directory, and then takes the same path as a file the directory scan found: a `result_file_imports` row and an
 * `ImportResultFileCommand` with the content inline.
 *
 * The identity of an upload is the SHA-256 of its bytes: the same body again is never imported twice. Answers follow
 * the contract the agent implements: 2xx and 409 mean "stored or known", 400, 413, 415 and 422 refuse the file for
 * good, everything else (the agent also retries 401, 403, 404 and 429) is retried.
 *
 * A game with no downloaded packs is accepted like any finished game (D-105): LAC needs to know that the game
 * ended to stop the running game state.
 */
readonly class AgentResultUploader
{
    public const int MAX_BYTES = 524288;
    /** A queued or processing import that did not finish in this time is queued again by the next upload. */
    public const int IN_FLIGHT_SECONDS = 300;

    public function __construct(
        private AgentSystems                     $systems,
        private ResultFileChecker                $checker,
        private ResultFileVersionFactory         $versionFactory,
        private ResultFileImportStateRepository  $stateRepository,
        private ResultImportDispatcher           $dispatcher,
        private ClockInterface                   $clock,
    ) {
    }

    /**
     * @param string|null $claimedHash The `X-Result-Hash` header: the agent's SHA-256 of the file
     * @param bool $sync Import before answering (for the operator and for tests); otherwise the import is queued
     */
    public function upload(Device $device, string $fileName, ?string $claimedHash, string $body, bool $sync = false): UploadOutcome {
        $system = $device->systemId === null ? null : $this->systems->find($device->systemId);
        if ($system === null) {
            return $this->refuse(403, 'The device is not registered for a system.');
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}\.game$/', $fileName) !== 1 || str_ends_with($fileName, '0000.game')) {
            return $this->refuse(400, 'The file name is not a result file name.');
        }
        $size = strlen($body);
        if ($size === 0) {
            return $this->refuse(400, 'The file is empty.');
        }
        if ($size > self::MAX_BYTES) {
            return $this->refuse(413, 'The file is too large.');
        }
        $hash = hash('sha256', $body);
        if ($claimedHash !== null && $claimedHash !== '' && ! hash_equals($hash, strtolower($claimedHash))) {
            // The bytes are not the ones the agent hashed: damaged in transit. Not a refusal of the file, so it is retried.
            return $this->refuse(412, 'The hash of the body differs from X-Result-Hash.');
        }
        if ( ! $this->checker->accepts($system->type, $fileName, $body)) {
            return $this->refuse(422, 'LAC cannot read this file as a ' . $system->type . ' result.');
        }

        $now = $this->clock->now();
        $path = ($system->resultsDir === ''
            ? 'agent://' . $system->id . '/'
            : trailingSlashIt($this->resolveDir($system->resultsDir))) . $fileName;
        $version = $this->versionFactory->fromMetadata($path, $now->getTimestamp(), $size, $hash);

        $state = $this->stateRepository->findByPathHash($version->pathHash);
        if ($state !== null && self::isKnown($state, $hash, $now)) {
            return new UploadOutcome(200, ['status' => 'duplicate', 'file' => $fileName, 'hash' => $hash]);
        }

        try {
            $this->stateRepository->saveSeen($version, $system->type, ResultFileImportStatus::QUEUED, $now);
            $command = ImportResultFileCommand::fromQueuedFile(
                QueuedResultFileImport::fromVersion($version, $system->type, $body),
            );
            if ( ! $sync) {
                $this->dispatcher->queue($command);
                return new UploadOutcome(202, ['status' => 'queued', 'file' => $fileName, 'hash' => $hash]);
            }
            $result = $this->dispatcher->runNow($command);
        } catch (Throwable $e) {
            // Not the agent's fault: it keeps the file and tries again.
            return $this->refuse(500, 'The import failed: ' . $e->getMessage());
        }

        return match ($result->status) {
            ResultFileImportStatus::IMPORTED => new UploadOutcome(
                201,
                ['status' => 'imported', 'file' => $fileName, 'hash' => $hash, 'game' => $result->gameCode],
            ),
            ResultFileImportStatus::FAILED => $this->refuse(500, 'The import failed: ' . ($result->error ?? 'unknown error')),
            default => new UploadOutcome(
                200,
                ['status' => $result->status->value, 'event' => $result->event, 'file' => $fileName, 'hash' => $hash],
            ),
        };
    }

    /**
     * Whether an upload of the content with this hash is already taken care of. A finished import is final; an import
     * in flight is trusted for a while, then queued again, so a lost queue job does not lose the game; a failed one is tried again.
     */
    public static function isKnown(ResultFileImportState $state, string $hash, DateTimeImmutable $now): bool {
        if ($state->seenHash !== $hash) {
            return false;
        }
        return match ($state->status) {
            ResultFileImportStatus::IMPORTED, ResultFileImportStatus::SKIPPED => true,
            ResultFileImportStatus::QUEUED => $state->queuedAt !== null
                && $now->getTimestamp() - $state->queuedAt->getTimestamp() < self::IN_FLIGHT_SECONDS,
            ResultFileImportStatus::PROCESSING => $state->processingStartedAt !== null
                && $now->getTimestamp() - $state->processingStartedAt->getTimestamp() < self::IN_FLIGHT_SECONDS,
            default => false,
        };
    }

    private function resolveDir(string $dir): string {
        if (str_starts_with($dir, DIRECTORY_SEPARATOR) || preg_match('/^[a-z]:[\/\\\\]/i', $dir) === 1) {
            return $dir;
        }
        return ROOT . $dir;
    }

    private function refuse(int $status, string $message): UploadOutcome {
        return new UploadOutcome($status, ['status' => 'refused', 'message' => $message]);
    }
}
