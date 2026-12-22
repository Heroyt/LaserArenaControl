<?php

declare(strict_types=1);

namespace App\Agent\Results;

use App\CQRS\Commands\ImportResultFileCommand;
use App\DataObjects\Import\ImportResultFileCommandResult;

/**
 * Hands an uploaded result file to the normal import path (the `ImportResultFileCommand` the directory scan uses).
 */
interface ResultImportDispatcher
{
    public function queue(ImportResultFileCommand $command): void;

    public function runNow(ImportResultFileCommand $command): ImportResultFileCommandResult;
}
