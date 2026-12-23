<?php

declare(strict_types=1);

namespace Tests\Support\Pages;

use Tests\Support\DisposableDatabase;

/**
 * One {@see PageWorld} for all the tests of a class, imported before the first and removed after the last.
 */
trait UsesPageWorld
{
    use DisposableDatabase;

    private static ?PageWorld $world = null;

    public static function tearDownAfterClass(): void {
        self::$world?->destroy();
        self::$world = null;
        parent::tearDownAfterClass();
    }

    /** @return array<string, string> Name in the world => name of a golden result file */
    abstract private static function games(): array;

    private function world(): PageWorld {
        if (self::$world === null) {
            $this->requireDisposableDatabase();
            if (PageWorld::hasGames()) {
                self::markTestSkipped('The page tests need a database without games.');
            }
            self::$world = PageWorld::create(static::games());
        }
        return self::$world;
    }
}
