<?php

declare(strict_types=1);

/*
 * Renders one page in a fresh process, the way a fresh HTTP worker does, and writes what it answered and how many
 * database queries the request ran. Used by Tests\Support\Pages\PageProbe, so that no cache filled by an earlier test
 * changes the number.
 *
 * Usage: php tests/bin/page-probe.php <path with query string> <output file> [ajax] [prepare]
 *
 * With `ajax`, the page is asked for the way its own script reloads it, which answers with the content alone.
 *
 * In the second run of the recorded pages (`LAC_TEST_UNIFIED=1`) the switch to the unified game tables is on, unless the
 * request only prepares a test's data (`prepare`).
 */

use Dibi\Event;
use Lsr\Db\DB;
use Tests\Support\InProcessClient;
use Tests\Support\Pages\PageGolden;
use Tests\Support\Pages\UnifiedPageRun;

require dirname(__DIR__) . '/bootstrap.php';

[, $path, $output] = $argv;
$ajax = ($argv[3] ?? '') === 'ajax';
$prepare = ($argv[4] ?? '') === 'prepare';

// The second run of the recorded pages; its preparation is not part of the page's queries
$unified = PageGolden::unified() && ! $prepare ? UnifiedPageRun::begin() : null;

$queries = [];
DB::getConnection()->connection->onEvent[] = static function (Event $event) use (&$queries): void {
    if (($event->type & Event::QUERY) !== 0) {
        $queries[] = $event->sql;
    }
};

$warnings = [];
set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
    $warnings[] = $message;
    return false;
}, E_WARNING);

ob_start();
$response = InProcessClient::send(
    'GET',
    $path,
    headers: ['X-Requested-With' => $ajax ? 'XMLHttpRequest' : null, 'Accept' => 'text/html'],
);
ob_end_clean();
$ran = $queries;
$unified?->end();

file_put_contents($output, json_encode([
    'status'  => $response->getStatusCode(),
    'headers' => array_map(static fn (array $values): string => implode(', ', $values), $response->getHeaders()),
    'body'    => (string) $response->getBody(),
    'queries' => $ran,
    'warnings' => array_values(array_unique($warnings)),
], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
