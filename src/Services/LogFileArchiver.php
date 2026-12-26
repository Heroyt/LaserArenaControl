<?php

declare(strict_types=1);

namespace App\Services;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RegexIterator;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Packs the daily log files (`<name>-YYYY-MM-DD.log`) older than the retention period into one zip per name and week
 * (`<archive>/<name>-YYYY-MM-W.zip`, the same layout `log:archive` makes) and deletes them.
 *
 * A log file is deleted only when it is older than the retention period (a file from today or yesterday is never
 * touched) and only after its copy in the archive was read back with the same size. A week that cannot be archived
 * keeps all its files and is reported, the other weeks are still archived.
 *
 * The request logs hold whole requests and responses, so they are not kept: {@see removeExpired()} deletes them.
 */
final readonly class LogFileArchiver
{
    /**
     * @param  string  $maxLogLife  Relative time (`strtotime()`): the files older than that are archived.
     * @param  string  $maxRequestLogLife  Relative time: the request logs and their archives older than that are deleted.
     */
    public function __construct(
        private string $maxLogLife = '-2 days',
        private string $maxRequestLogLife = '-1 month',
    ) {
    }

    /**
     * Deletes the request logs (`guzzle-*.log`), their archives and the `logs.zip` of the last download that were not
     * written to for longer than the retention period of request logs.
     *
     * @param  non-empty-string  $logDir
     * @return list<string>  Messages about the files that could not be deleted.
     */
    public function removeExpired(string $logDir, ?int $now = null): array {
        $cutoff = strtotime($this->maxRequestLogLife, $now ?? time());
        if ($cutoff === false) {
            return ['Invalid log retention "' . $this->maxRequestLogLife . '".'];
        }

        $logDir = rtrim($logDir, '/') . '/';
        $files = [
            ...(glob($logDir . 'guzzle-*.log') ?: []),
            ...(glob($logDir . 'archive/guzzle-*.zip') ?: []),
            $logDir . 'logs.zip',
        ];
        $errors = [];
        foreach ($files as $file) {
            if (is_file($file) && filemtime($file) < $cutoff && ! @unlink($file)) {
                $errors[] = 'Cannot delete ' . basename($file) . '.';
            }
        }
        return $errors;
    }

    /**
     * @param  non-empty-string  $logDir
     * @param  non-empty-string  $archiveDir  Absolute path of the directory for the zip files.
     * @param  int|null  $now  Unix time the retention period is counted from.
     * @return list<string>  Messages about the weeks that were not archived (nothing was deleted for them).
     */
    public function archive(string $logDir, string $archiveDir, ?int $now = null): array {
        $cutoff = strtotime($this->maxLogLife, $now ?? time());
        if ($cutoff === false) {
            return ['Invalid log retention "' . $this->maxLogLife . '".'];
        }

        $archiveDir = rtrim($archiveDir, '/') . '/';
        $groups = [];
        foreach ($this->logFiles($logDir) as $path) {
            $fileName = basename($path);
            if (preg_match('/^(.+)-(\d{4}-\d{2}-\d{2})\.log$/', $fileName, $matches) !== 1) {
                continue;
            }
            $date = strtotime($matches[2]);
            if ($date === false || $date >= $cutoff) {
                continue;
            }
            $key = $matches[1] . '-' . date('Y-m-W', $date);
            $groups[$key][] = $path;
        }

        $errors = [];
        foreach ($groups as $key => $files) {
            try {
                $this->archiveWeek($logDir, $archiveDir, (string) $key, $files);
            } catch (Throwable $e) {
                $errors[] = $key . ': ' . $e->getMessage();
            }
        }
        return $errors;
    }

    /**
     * @return list<string>
     */
    private function logFiles(string $logDir): array {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($logDir));
        $it = new RegexIterator($it, '/.*-\d{4}-\d{2}-\d{2}\.log$/');
        $files = [];
        foreach ($it as $file) {
            // Only regular files: a directory (or a broken link) that happens to be named like a log is left alone.
            if (is_file((string) $file)) {
                $files[] = (string) $file;
            }
        }
        sort($files);
        return $files;
    }

    /**
     * @param  non-empty-list<string>  $files
     */
    private function archiveWeek(string $logDir, string $archiveDir, string $key, array $files): void {
        if ( ! is_dir($archiveDir) && ! @mkdir($archiveDir, 0777, true) && ! is_dir($archiveDir)) {
            throw new RuntimeException('Cannot create the archive directory.');
        }
        $zipPath = $archiveDir . $key . '.zip';

        if (is_dir($zipPath)) {
            throw new RuntimeException('The archive path is a directory.');
        }
        if (is_file($zipPath) && filesize($zipPath) === 0) {
            // What an interrupted run leaves behind; ZipArchive would deprecate opening an empty file.
            unlink($zipPath);
        }

        $zip = new ZipArchive();
        $code = $zip->open($zipPath, ZipArchive::CREATE);
        if ($code !== true) {
            throw new RuntimeException('Cannot open the archive (code ' . $code . ').');
        }
        // The entry is the path in the log directory (just the file name for a file directly in it, as `log:archive`
        // makes it), so the same name in two directories cannot overwrite each other.
        $entries = [];
        $prefix = rtrim($logDir, '/') . '/';
        foreach ($files as $file) {
            $entry = str_starts_with($file, $prefix) ? substr($file, strlen($prefix)) : basename($file);
            if ( ! @$zip->addFile($file, $entry)) {
                $zip->unchangeAll();
                $zip->close();
                throw new RuntimeException('Cannot add ' . basename($file) . ' to the archive.');
            }
            $entries[$file] = $entry;
        }
        if ( ! @$zip->close()) {
            throw new RuntimeException('Cannot write the archive.');
        }

        // Read the archive back: a file is deleted only when its copy is in the zip with the same size.
        $check = new ZipArchive();
        if ($check->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Cannot read the archive back.');
        }
        try {
            foreach ($entries as $file => $entry) {
                $stat = $check->statName($entry);
                clearstatcache(true, $file);
                if ($stat === false || $stat['size'] !== filesize($file)) {
                    throw new RuntimeException('The archive does not hold ' . basename($file) . ' completely.');
                }
            }
        } finally {
            $check->close();
        }

        foreach (array_keys($entries) as $file) {
            @unlink($file);
        }
    }
}
