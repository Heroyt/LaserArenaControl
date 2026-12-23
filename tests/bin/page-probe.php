<?php

declare(strict_types=1);

/*
 * Renders one page in a fresh process, the way a fresh HTTP worker does, and writes what it answered and how many
 * database queries the request ran. Used by Tests\Support\Pages\PageProbe, so that no cache filled by an earlier test
 * changes the number.
 *
 * Usage: php tests/bin/page-probe.php <path with query string> <output file>
 */

use Dibi\Event;
use Lsr\Db\DB;
use Tests\Support\InProcessClient;

require dirname(__DIR__) . '/bootstrap.php';

[, $path, $output] = $argv;

$queries = [];
DB::getConnection()->connection->onEvent[] = static function (Event $event) use (&$queries): void {
    if (($event->type & Event::QUERY) !== 0) {
        $queries[] = $event->sql;
    }
};

ob_start();
// A full page, as a browser asks for it.
$response = InProcessClient::send('GET', $path, headers: ['X-Requested-With' => null, 'Accept' => 'text/html']);
ob_end_clean();

file_put_contents($output, json_encode([
    'status'  => $response->getStatusCode(),
    'headers' => array_map(static fn (array $values): string => implode(', ', $values), $response->getHeaders()),
    'body'    => (string) $response->getBody(),
    'queries' => $queries,
], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
