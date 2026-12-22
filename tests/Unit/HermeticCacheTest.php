<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\App;
use Lsr\Caching\Cache;
use Nette\Caching\Storages\DevNullStorage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Golden\GoldenFixtures;

final class HermeticCacheTest extends TestCase
{
    protected function setUp(): void {
        parent::setUp();
        GoldenFixtures::useApplicationContainer();
    }

    /**
     * A CI container has no `redis` host: a unit test that reached the application cache used to connect to it, and
     * the connection warning landed in the output of the code under test (the golden files).
     */
    #[Test]
    public function the_application_cache_is_not_backed_by_redis(): void {
        $cache = App::getService('cache');
        self::assertInstanceOf(Cache::class, $cache);
        self::assertInstanceOf(DevNullStorage::class, $cache->getStorage());

        $calls = 0;
        $compute = static function () use (&$calls): string {
            $calls++;
            return 'value';
        };
        self::assertSame('value', $cache->load('hermetic.key', $compute));
        self::assertSame('value', $cache->load('hermetic.key', $compute));
        self::assertSame(2, $calls, 'Nothing is stored between calls, so no test sees the value of another.');
    }
}
