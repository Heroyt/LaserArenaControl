<?php

declare(strict_types=1);

namespace App\Cron;

use App\Core\Telemetry\Telemetry;
use App\CQRS\Commands\ImportResultFileCommand;
use App\CQRS\Commands\ScanResultsDirectoryCommand;
use App\Models\System;
use App\Services\ResultContentRetention;
use App\Services\ResultFileSettling;
use App\Services\ResultsDirectoryScanner;
use Lsr\CQRS\CommandBus;
use Lsr\Logging\Logger;
use Psr\Clock\ClockInterface;
use Spiral\RoadRunner\Metrics\Metrics;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Throwable;

/**
 * Import of the results folders, every few seconds. The result upload of the agent is the primary way; this scan is the
 * fallback for consoles whose results folder is mounted or local (D-36).
 *
 * Only files the console finished writing are read, see {@see ResultFileSettling}. After the folders, the job queues
 * again what only LAC can bring back, also of uploaded files, see {@see ResultsDirectoryScanner::claimDue()}, and
 * removes the old content of uploads, see {@see ResultContentRetention}.
 */
final readonly class ResultsImportJob extends CronJob
{
    private const string LOCK = 'results-directory-scan';

    private Logger $logger;

    /**
     * @param list<string> $defaultDirs Scanned besides the folders of the active systems: a system without a configured
     *                                  folder relies on them
     * @param int          $lockTtl     Seconds the lock lasts without being renewed
     * @param positive-int $batchSize   Files of one scan command; the lock is renewed before each
     */
    public function __construct(
        private CommandBus         $commandBus,
        private ResultFileSettling $settling,
        private ResultsDirectoryScanner $scanner,
        private ResultContentRetention  $retention,
        private ClockInterface     $clock,
        private LockFactory        $lockFactory,
        Metrics                    $metrics,
        private array              $defaultDirs = ['lmx/results', 'lmx6/results'],
        private int                $lockTtl = 60,
        private int                $batchSize = 100,
    ) {
        parent::__construct($metrics);
        $this->logger = Telemetry::logger(LOG_DIR, 'cron');
    }

    protected function metricLabel(): string {
        return 'results_import';
    }

    protected function execute(): void {
        // One scan at a time, also with a second scheduler process (a restart overlapping, a manual `scheduler:run`).
        $lock = $this->lockFactory->createLock(self::LOCK, $this->lockTtl);
        if ( ! $lock->acquire()) {
            return;
        }

        try {
            $this->metrics->add('cron_job_started', 1, [$this->metricLabel()]);
            $ok = true;
            foreach ($this->resultsDirs() as $dir) {
                $ok = $this->scanDir($dir, $lock) && $ok;
            }
            $ok = $this->importDue($lock) && $ok;
            $ok = $this->removeExpiredContent() && $ok;
            if ($ok) {
                $this->metrics->add('cron_job_ok', 1, [$this->metricLabel()]);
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
     *
     * @return bool Whether every due file of the folder was looked at
     */
    private function scanDir(string $dir, LockInterface $lock): bool {
        $files = glob($dir . '*.game');
        if ($files === false) {
            return false;
        }
        // 0000.game is the prepared game the console reads, not a result.
        $files = array_values(
            array_filter($files, static fn (string $file): bool => ! str_ends_with($file, '0000.game')),
        );

        $ok = true;
        $queued = $seen = $errors = 0;
        foreach (array_chunk($this->settling->due($dir, $files, time()), $this->batchSize) as $batch) {
            // The command reads and looks up every file of the batch before it returns. Renewed before each batch, the
            // lock outlives a scan of any number of files.
            $lock->refresh();
            try {
                $response = $this->commandBus->dispatch(new ScanResultsDirectoryCommand($dir, files: $batch));
            } catch (Throwable $e) {
                $this->logger->exception($e);
                $this->reportFailure($e);
                $ok = false;
                continue;
            }
            $queued += $response->queued;
            $seen += $response->seen;
            $errors += count($response->errors);
        }

        if ($queued > 0) {
            $this->metrics->add('import_planned', $queued, ['cron']);
        }
        if ($queued > 0 || $errors > 0) {
            $this->logger->info('Queued ' . $queued . '/' . $seen . ' changed result files for import.');
        }

        return $ok;
    }

    private function removeExpiredContent(): bool {
        try {
            $removed = $this->retention->removeExpired($this->clock->now());
        } catch (Throwable $e) {
            $this->logger->exception($e);
            $this->reportFailure($e);
            return false;
        }

        if ($removed > 0) {
            $this->logger->info('Removed the stored content of ' . $removed . ' old uploads.');
        }

        return true;
    }

    /**
     * @return bool Whether all due imports were queued
     */
    private function importDue(LockInterface $lock): bool {
        try {
            $lock->refresh();
            $files = $this->scanner->claimDue($this->clock->now());
            foreach ($files as $file) {
                // One that cannot be queued stays `queued` and is due again later.
                $this->commandBus->dispatchAsync(ImportResultFileCommand::fromQueuedFile($file));
            }
        } catch (Throwable $e) {
            $this->logger->exception($e);
            $this->reportFailure($e);
            return false;
        }

        if ($files !== []) {
            $this->metrics->add('import_planned', count($files), ['cron']);
            $this->logger->info('Queued ' . count($files) . ' result files for another import.');
        }

        return true;
    }
}
