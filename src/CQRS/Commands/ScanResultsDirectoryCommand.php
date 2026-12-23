<?php

declare(strict_types=1);

namespace App\CQRS\Commands;

use App\CQRS\CommandHandlers\ScanResultsDirectoryCommandHandler;
use App\DataObjects\Import\ResultsScanResult;
use Lsr\CQRS\CommandInterface;

/**
 * @implements CommandInterface<ResultsScanResult>
 */
final readonly class ScanResultsDirectoryCommand implements CommandInterface
{
    /**
     * @param non-empty-string  $dir
     * @param list<string>|null $files Only these files of the directory, null for all
     */
    public function __construct(
        public string $dir,
        public bool   $all = false,
        public int    $limit = 0,
        public bool $includeContent = false,
        public int  $maxContentBytes = 65536,
        public bool $queueImports = true,
        public bool $forceImport = false,
        public bool $processImports = false,
        public int $importTimeoutSeconds = 30,
        public ?array $files = null,
    ) {
    }

    public function getHandler(): string {
        return ScanResultsDirectoryCommandHandler::class;
    }
}
