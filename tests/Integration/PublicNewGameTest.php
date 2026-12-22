<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use Lsr\Caching\Cache;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\InProcessClient;

/**
 * `GET /public` on a database without any laser game system.
 *
 * Needs the database installed (`bin/console install`), Redis and the built frontend (`dist/theme.css`, `pnpm build`);
 * run with `composer test:integration`. The systems are removed inside a transaction that is rolled back.
 */
final class PublicNewGameTest extends TestCase
{
    protected function setUp(): void {
        if ( ! is_file(ROOT . 'dist/theme.css')) {
            self::markTestSkipped('The page needs the built frontend (pnpm build).');
        }
        self::clearCache();
        DB::getConnection()->begin();
        // Cascades to everything that belongs to a system (vests, game modes, games...).
        DB::getConnection()->query('SET FOREIGN_KEY_CHECKS = 0');
        DB::delete('systems', ['1=1']);
        DB::getConnection()->query('SET FOREIGN_KEY_CHECKS = 1');
    }

    protected function tearDown(): void {
        DB::getConnection()->rollback();
        // Do not leave the cached "no systems" results for other tests.
        self::clearCache();
    }

    #[Test]
    public function an_empty_database_shows_the_empty_state(): void {
        $response = InProcessClient::send('GET', '/public');
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Zatím zde nejsou žádné hry.', $body);
        self::assertStringContainsString('alert-warning', $body);
        self::assertStringNotContainsString('id="new-game-content"', $body);
        // A transient empty state must not be cached by the browser.
        self::assertSame('', $response->getHeaderLine('Expires'));
    }

    private static function clearCache(): void {
        $cache = App::getService('cache');
        assert($cache instanceof Cache);
        $cache->clean([Cache::All => true]);
    }
}
