<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Info;
use Dibi\DriverException;
use Lsr\Db\DB;
use PHPUnit\Framework\TestCase;
use Tests\Support\DisposableDatabase;

/**
 * A setting that cannot be saved is reported without the credential it holds.
 *
 * Needs the database (`bin/console install`) and Redis; run with `composer test:db`.
 */
class FailedSettingSaveTest extends TestCase
{
    use DisposableDatabase;

    private const string KEY = 'k3yAbCdEfGhIjKlMnOpQrStUvWxYz0123456789';

    public function test_the_error_of_a_failed_save_holds_no_credential(): void {
        $this->requireDisposableDatabase();
        DB::getConnection()->connection->nativeQuery(
            'CREATE TRIGGER refuse_setting BEFORE INSERT ON ' . Info::TABLE . " FOR EACH ROW SIGNAL SQLSTATE '45000'",
        );
        try {
            Info::set('liga_api_key', self::KEY);
            self::fail('The save did not fail.');
        } catch (DriverException $e) {
            // What the worker writes to the error output of the container
            $output = (string) $e;
        } finally {
            DB::getConnection()->connection->nativeQuery('DROP TRIGGER refuse_setting');
            Info::clearStaticCache();
        }

        self::assertStringContainsString('liga_api_key', $output);
        self::assertStringNotContainsString(substr(self::KEY, 0, 5), $output);
    }
}
