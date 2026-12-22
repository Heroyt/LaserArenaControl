<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\Info;
use App\Install\Seeder;
use Lsr\Caching\Cache;
use Lsr\Core\Config;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `bin/console install` runs on every container start: in the test environment it must not seed the live LaserLiga.
 *
 * Needs the database installed (run with `composer test:integration`). The stored URL is put back after each test.
 */
final class SeederLigaApiUrlTest extends TestCase
{
    private mixed $url = null;

    protected function setUp(): void {
        $this->url = DB::select(Info::TABLE, '[value]')->where('[key] = %s', 'liga_api_url')->fetchSingle(false);
    }

    protected function tearDown(): void {
        if ($this->url === null) {
            DB::delete(Info::TABLE, ['[key] = %s', 'liga_api_url']);
        } else {
            DB::replace(Info::TABLE, [['key' => 'liga_api_url', 'value' => $this->url]]);
        }
        Info::clearStaticCache();
        /** @var Cache $cache */
        $cache = App::getService('cache');
        $cache->clean([Cache::Tags => ['info/liga_api_url']]);
    }

    #[Test]
    public function an_install_in_the_test_environment_seeds_the_non_production_url(): void {
        /** @var Config $config */
        $config = App::getServiceByType(Config::class);
        $expected = $config->getConfig('ENV')['LIGA_API_URL'] ?? null;
        self::assertIsString($expected, 'phpunit.xml must set LIGA_API_URL.');

        self::assertTrue(Seeder::install());

        $seeded = Info::get('liga_api_url', null, false);
        self::assertSame($expected, $seeded);
        self::assertNotSame(Seeder::DEFAULT_LIGA_API_URL, $seeded);
    }
}
