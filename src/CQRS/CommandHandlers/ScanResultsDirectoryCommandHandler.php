<?php

declare(strict_types=1);

namespace App\CQRS\CommandHandlers;

use App\CQRS\Commands\ImportResultFileCommand;
use App\CQRS\Commands\ScanResultsDirectoryCommand;
use App\DataObjects\Import\ResultsScanResult;
use App\Services\ResultsDirectoryScanner;
use Lsr\CQRS\CommandBus;
use Lsr\CQRS\CommandHandlerInterface;
use Lsr\CQRS\CommandInterface;

readonly class ScanResultsDirectoryCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private ResultsDirectoryScanner $scanner,
        private CommandBus $commandBus,
    ) {
    }

    /**
     * @param ScanResultsDirectoryCommand $command
     */
    public function handle(CommandInterface $command): ResultsScanResult {
        $result = $this->scanner->scan(
            $command->dir,
            $command->all,
            $command->limit,
            $command->includeContent,
            $command->maxContentBytes,
            $command->files,
        );
        if ($command->processImports) {
            $importResults = [];
            foreach ($result->queuedFiles as $queuedFile) {
                $importResults[] = $this->commandBus->dispatch(
                    ImportResultFileCommand::fromQueuedFile(
                        $queuedFile,
                        $command->importTimeoutSeconds,
                        $command->forceImport,
                    ),
                );
            }

            return $result->withImportResults($importResults);
        }

        if ($command->queueImports) {
            foreach ($result->queuedFiles as $queuedFile) {
                $this->commandBus->dispatchAsync(
                    ImportResultFileCommand::fromQueuedFile($queuedFile, force: $command->forceImport),
                );
            }
        }

        return $result;
    }
}
