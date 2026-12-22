<?php

declare(strict_types=1);

namespace Tests\Support\Agent;

use App\Agent\Results\ResultImportDispatcher;
use App\CQRS\Commands\ImportResultFileCommand;
use App\DataObjects\Import\ImportResultFileCommandResult;

/**
 * Keeps what would go to the job queue, which a test run does not have.
 */
final class RecordingResultImportDispatcher implements ResultImportDispatcher
{
    /** @var list<ImportResultFileCommand> */
    public array $queued = [];

    public function __construct(private readonly ResultImportDispatcher $inner) {
    }

    public function queue(ImportResultFileCommand $command): void {
        $this->queued[] = $command;
    }

    public function runNow(ImportResultFileCommand $command): ImportResultFileCommandResult {
        return $this->inner->runNow($command);
    }
}
