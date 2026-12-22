<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Golden\GoldenFixtures;
use Tests\Support\RouteTable;

/**
 * Pins the whole route table (method, path, handler, middleware, name) so that a router or
 * route-file refactor cannot silently add, drop or rename a route.
 *
 * Regenerate deliberately with: UPDATE_ROUTE_SNAPSHOT=1 vendor/bin/phpunit tests/Unit/RouteTableTest.php
 */
final class RouteTableTest extends TestCase
{
    private const string SNAPSHOT = __DIR__ . '/../Fixtures/routes.snapshot.txt';

    protected function setUp(): void {
        parent::setUp();
        // The route files read services from the container; other tests replace it with a stub.
        GoldenFixtures::useApplicationContainer();
    }

    #[Test]
    public function the_route_table_matches_the_snapshot(): void {
        $actual = implode("\n", RouteTable::lines()) . "\n";

        if (getenv('UPDATE_ROUTE_SNAPSHOT') === '1') {
            file_put_contents(self::SNAPSHOT, $actual);
        }

        self::assertStringEqualsFile(self::SNAPSHOT, $actual);
    }
}
