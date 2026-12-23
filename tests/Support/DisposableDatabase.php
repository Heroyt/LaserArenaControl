<?php

declare(strict_types=1);

namespace Tests\Support;

use Lsr\Db\DB;

/**
 * The guard of tests that change the schema of the configured database: they run only on a database made for tests, never
 * on the `lac` database of an installation or of a development stack.
 */
trait DisposableDatabase
{
    /**
     * @param string ...$droppedTables Tables the test drops: it is skipped when one of them holds rows
     */
    private function requireDisposableDatabase(string ...$droppedTables): void {
        $database = (string) DB::query('SELECT DATABASE()')->fetchSingle();
        if ( ! str_ends_with($database, '_test')) {
            self::markTestSkipped(
                'The test changes the schema: it runs only on a database whose name ends with _test, not on "' . $database . '".',
            );
        }
        foreach ($droppedTables as $table) {
            if (DB::query('SHOW TABLES LIKE %s', $table)->fetch(false) === null) {
                continue;
            }
            if (DB::query('SELECT 1 FROM %n LIMIT 1', $table)->fetch(false) !== null) {
                self::markTestSkipped('The test drops the table "' . $table . '", which holds rows.');
            }
        }
    }
}
