<?php

declare(strict_types=1);

namespace Tests\Support\Pages;

use Dom\HTMLDocument;
use RuntimeException;

/**
 * One page as the application answers it, rendered by `tests/bin/page-probe.php` in a process of its own.
 */
final readonly class PageProbe
{
    public HTMLDocument $document;

    /**
     * @param array<string, string> $headers
     * @param list<string> $queries The SQL the request ran
     * @param list<string> $warnings The PHP warnings the request raised, each once
     */
    private function __construct(
        public int    $status,
        public array  $headers,
        public string $body,
        public array  $queries,
        public array  $warnings,
    ) {
        $this->document = HTMLDocument::createFromString($body === '' ? '<!DOCTYPE html>' : $body, LIBXML_NOERROR);
    }

    /**
     * @param bool $ajax Asked the way the page's own script reloads it, for the content alone
     * @param bool $prepare A request that prepares the test's data: with the legacy tables in the second run too
     * @param bool $warm Run with the application's cache, and count a request that follows another one for the same page
     */
    public static function get(string $path, bool $ajax = false, bool $prepare = false, bool $warm = false): self {
        $output = tempnam(sys_get_temp_dir(), 'lac-page');
        if ($output === false) {
            throw new RuntimeException('Cannot create a temporary file');
        }
        $process = proc_open(
            // As in production: a PHP warning goes to the log, not into the page. The memory limit ends a page that
            // would not, whatever the machine's own limit is.
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'memory_limit=256M', ROOT . 'tests/bin/page-probe.php', $path, $output, $ajax ? 'ajax' : '', $prepare ? 'prepare' : '', $warm ? 'warm' : ''],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            ROOT,
        );
        if ($process === false) {
            throw new RuntimeException('Cannot start the page probe');
        }
        $log = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        $json = (string) file_get_contents($output);
        unlink($output);
        if ($exit !== 0 || $json === '') {
            throw new RuntimeException('The page probe failed for ' . $path . ' (exit ' . $exit . '): ' . $log);
        }
        /** @var array{status:int,headers:array<string,string>,body:string,queries:list<string>,warnings:list<string>} $data */
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        return new self($data['status'], $data['headers'], $data['body'], $data['queries'], $data['warnings']);
    }
}
