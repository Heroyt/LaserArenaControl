<?php

declare(strict_types=1);

namespace App\Agent\Results;

use App\CQRS\Commands\ImportResultFileCommand;
use App\DataObjects\Import\ImportResultFileCommandResult;
use Lsr\CQRS\CommandBus;

readonly class CommandBusResultImportDispatcher implements ResultImportDispatcher
{
    public function __construct(private CommandBus $commandBus) {
    }

    public function queue(ImportResultFileCommand $command): void {
        $this->commandBus->dispatchAsync($command);
    }

    public function runNow(ImportResultFileCommand $command): ImportResultFileCommandResult {
        return $this->commandBus->dispatch($command);
    }
}
