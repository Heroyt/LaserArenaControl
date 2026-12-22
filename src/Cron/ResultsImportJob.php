<?php

declare(strict_types=1);

namespace App\Cron;

use App\CQRS\Commands\ScanResultsDirectoryCommand;
use App\Models\System;
use App\Services\ResultFileSettling;
use Lsr\CQRS\CommandBus;
use Lsr\Logging\Logger;
use Spiral\RoadRunner\Metrics\Metrics;
use Symfony\Component\Lock\LockFactory;
use Throwable;

/**
 * Import of the results folders, every few seconds. The result upload of the agent is the primary way; this scan is the
 * fallback for consoles whose results folder is mounted or local (D-36).
 *
 * Only files the console finished writing are read, see {@see ResultFileSettling}.
 */
final readonly class ResultsImportJob extends CronJob
{
    private const string LOCK = 'results-directory-scan';
    private const int LOCK_TTL_SECONDS = 60;

    private Logger $logger;

    /**
     * @param list<string> $defaultDirs Scanned besides the folders of the active systems: a system without a configured
     *                                  folder relies on them
     */
    public function __construct(
        private CommandBus         $commandBus,
        private ResultFileSettling $settling,
        private LockFactory        $lockFactory,
        Metrics                    $metrics,
        private array              $defaultDirs = ['lmx/results', 'lmx6/results'],
    ) {
        parent::__construct($metrics);
        $this->logger = new Logger(LOG_DIR, 'cron');
    }

    protected function metricLabel(): string {
        return 'results_import';
    }

    protected function execute(): void {
        // One scan at a time, also with a second scheduler process (a restart overlapping, a manual `scheduler:run`).
        $lock = $this->lockFactory->createLock(self::LOCK, self::LOCK_TTL_SECONDS);
        if ( ! $lock->acquire()) {
            return;
        }

        try {
            $this->metrics->add('cron_job_started', 1, [$this->metricLabel()]);
            foreach ($this->resultsDirs() as $dir) {
                $this->scanDir($dir);
                $lock->refresh();
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * @return list<non-empty-string> Existing results folders, each once, with a trailing slash
     */
    private function resultsDirs(): array {
        $configured = array_map(
            static fn (System $system): string => $system->resultsDir,
            array_values(System::getActive(false)),
        );

        $dirs = [];
        foreach ([...$this->defaultDirs, ...$configured] as $dir) {
            if ($dir === '') {
                continue;
            }
            if ( ! str_starts_with($dir, DIRECTORY_SEPARATOR) && preg_match('/^[a-z]:[\/\\\\]/i', $dir) !== 1) {
                $dir = ROOT . $dir;
            }
            $path = realpath($dir);
            if ($path === false || ! is_dir($path)) {
                continue;
            }
            $dirs[$path] = $path . '/';
        }

        return array_values($dirs);
    }

    /**
     * @param non-empty-string $dir
     */
    private function scanDir(string $dir): void {
        $files = glob($dir . '*.game');
        if ($files === false) {
            return;
        }
        // 0000.game is the prepared game the console reads, not a result.
        $files = array_values(
            array_filter($files, static fn (string $file): bool => ! str_ends_with($file, '0000.game')),
        );
        $due = $this->settling->due($dir, $files, time());
        if ($due === []) {
            return;
        }

        try {
            $response = $this->commandBus->dispatch(new ScanResultsDirectoryCommand($dir, files: $due));
        } catch (Throwable $e) {
            $this->logger->exception($e);
            $this->metrics->add('cron_job_error', 1, [$this->metricLabel()]);
            return;
        }

        if ($response->queued > 0) {
            $this->metrics->add('import_planned', $response->queued, ['cron']);
        }
        if ($response->queued > 0 || $response->errors !== []) {
            $this->logger->info(
                'Queued ' . $response->queued . '/' . $response->seen . ' changed result files for import.',
            );
        }
        $this->metrics->add('cron_job_ok', 1, [$this->metricLabel()]);
    }
}
