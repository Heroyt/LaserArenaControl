<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\GameModels\Game\PrintStyle;
use Lsr\Caching\Cache;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\InProcessClient;

/**
 * `GET /gate` (the full page, not the AJAX partial) when no print style applies today.
 *
 * Needs the database installed (`bin/console install`), Redis and the built frontend (`dist/`, `pnpm build`);
 * run with `composer test:integration`. The print styles are changed inside a transaction that is rolled back.
 */
final class GateWithoutPrintStyleTest extends TestCase
{
    protected function setUp(): void {
        self::clearCache();
        PrintStyle::$gotVars = false;
        DB::getConnection()->begin();
        // Cascades to the date ranges.
        DB::delete(PrintStyle::TABLE, ['1=1']);
    }

    protected function tearDown(): void {
        DB::getConnection()->rollback();
        // Do not leave the cached active style for other tests.
        self::clearCache();
    }

    #[Test]
    public function the_gate_is_shown_without_any_print_style(): void {
        self::assertNull(PrintStyle::getActiveStyle());

        $response = self::getGate();

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = (string) $response->getBody();
        self::assertStringContainsString('<html', $body, 'The full page, not a partial.');
        self::assertStringNotContainsString('.bg-print-primary', $body);
    }

    #[Test]
    public function the_default_print_style_is_applied_to_the_gate(): void {
        DB::insert(PrintStyle::TABLE, [
            'name'          => 'Gate test',
            'color_dark'    => '#112233',
            'color_light'   => '#334455',
            'color_primary' => '#556677',
            'default'       => 1,
        ]);

        $response = self::getGate();

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = (string) $response->getBody();
        self::assertStringContainsString('.bg-print-primary', $body);
        self::assertStringContainsString('--print-primary: #556677;', $body);
    }

    private static function getGate(): ResponseInterface {
        return InProcessClient::send(
            'GET',
            '/gate',
            headers: ['Accept' => 'text/html', 'X-Requested-With' => null],
        );
    }

    private static function clearCache(): void {
        $cache = App::getService('cache');
        assert($cache instanceof Cache);
        $cache->clean([Cache::All => true]);
    }
}
