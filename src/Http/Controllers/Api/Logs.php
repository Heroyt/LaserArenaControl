<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Core\Telemetry\Telemetry;
use FilesystemIterator;
use JsonException;
use Lsr\Core\Controllers\ApiController;
use Lsr\Core\Requests\Request;
use Lsr\Logging\Exceptions\ArchiveCreationException;
use Lsr\Logging\Exceptions\DirectoryCreationException;
use Psr\Http\Message\ResponseInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RegexIterator;
use SplFileInfo;
use ZipArchive;

class Logs extends ApiController
{
    /**
     * @throws JsonException
     */
    public function show(Request $request): ResponseInterface {
        try {
            $logger = Telemetry::logger(LOG_DIR . 'api/', 'logs');
            $logger->info('Showing logs (' . $request->getIp() . ')');
        } catch (DirectoryCreationException) {
            $logger = null;
        }

        $log = $request->getGet('log', '');
        if (empty($log)) {
            return $this->respond('Missing required argument "log".', 400);
        }
        $date = $request->getGet('date', date('Y-m-d'));
        if ( ! is_string($log) || ! $this->isDate($date)) {
            return $this->respond('Invalid argument "log" or "date".', 400);
        }
        $path = $this->findLog($log) ?? $this->findLog($log . '-' . $date);
        if ($path === null || ! is_readable($path)) {
            return $this->respond('Log file "' . $log . '-' . $date . '.log" does not exist or is not readable.', 404);
        }

        /** @var string $contents */
        $contents = file_get_contents($path);

        preg_match_all('/(^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})] ([A-Z]+): ([^\[]+))/m', $contents, $matches);
        $lines = [];
        foreach ($matches[0] as $key => $line) {
            $lines[] = [
                'time'     => $matches[2][$key],
                'severity' => $matches[3][$key],
                'contents' => $matches[4][$key],
            ];
        }

        return $this->respond(['success' => true, 'lines' => $lines]);
    }

    /**
     * @throws ArchiveCreationException
     */
    public function download(Request $request): ResponseInterface {
        try {
            $logger = Telemetry::logger(LOG_DIR . 'api/', 'logs');
            $logger->info('Downloading logs (' . $request->getIp() . ')');
        } catch (DirectoryCreationException) {
            $logger = null;
        }

        $log = $request->getGet('log', '');
        $date = $request->getGet('date', date('Y-m-d'));
        if ( ! is_string($log) || ! $this->isDate($date)) {
            return $this->respond('Invalid argument "log" or "date".', 400);
        }
        if ( ! empty($log)) {
            $logFile = $log . '-' . $date . '.log';
            $path = $this->findLog($log . '-' . $date);
            if ($path === null || ! is_readable($path)) {
                return $this->respond('Log file "' . $logFile . '" does not exist or is not readable.', 404);
            }
            header('Content-Type: text/plain');
            header('Content-Disposition: attachment; filename="' . $logFile . '"');
            header('Content-Length: ' . filesize($path));
            http_response_code(200);
            echo file_get_contents($path);
            exit;
        }

        $archive = new ZipArchive();
        // Built anew for every download: what was deleted from the log directory since must not stay in it
        $test = $archive->open(LOG_DIR . 'logs.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($test !== true) {
            throw new ArchiveCreationException($test);
        }

        $Directory = new RecursiveDirectoryIterator(LOG_DIR);
        $Iterator = new RecursiveIteratorIterator($Directory);
        $Regex = new RegexIterator($Iterator, '/^.+\.(?:log|zip)/i', RegexIterator::MATCH);
        foreach ($Regex as $file) {
            if (is_array($file)) {
                $file = $file[0];
            }
            $fileName = str_replace(LOG_DIR, '', $file);
            if ($fileName === 'logs.zip') {
                continue;
            }
            $archive->addFile($file, $fileName);
        }
        $archive->close();

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="logs.zip"');
        header("Content-Length: " . filesize(LOG_DIR . 'logs.zip'));
        http_response_code(200);
        readfile(LOG_DIR . 'logs.zip');
        exit;
    }

    /**
     * A `date` argument has the shape of the date in the name of a daily log.
     *
     * @phpstan-assert-if-true string $date
     */
    private function isDate(mixed $date): bool {
        return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1;
    }

    /**
     * The file of one of the application's own logs, by its name in the log directory without `.log` (`cron`,
     * `results/import-command-2027-01-01`), or null. The name is only compared with the names of the files there: a
     * path is never built from it.
     */
    private function findLog(string $name): ?string {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(LOG_DIR, FilesystemIterator::SKIP_DOTS));
        /** @var SplFileInfo $file */
        foreach ($files as $path => $file) {
            if (substr((string) $path, strlen(LOG_DIR)) === $name . '.log' && $file->isFile() && ! $file->isLink()) {
                return (string) $path;
            }
        }
        return null;
    }
}
