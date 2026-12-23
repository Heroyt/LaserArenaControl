<?php

declare(strict_types=1);

namespace Tests\Integration;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\DisposableDatabase;
use Tests\Support\Pages\PageProbe;
use Tests\Support\Pages\PageWorld;

/**
 * The lists of games before any game was played (LAC-32). Needs an installed database without games, made for tests,
 * and Redis; run with `composer test:integration`.
 */
final class GameListsWithoutGamesTest extends TestCase
{
    use DisposableDatabase;

    protected function setUp(): void {
        parent::setUp();
        $this->requireDisposableDatabase();
        if (PageWorld::hasGames()) {
            self::markTestSkipped('The page tests need a database without games.');
        }
    }

    public static function lists(): Generator {
        // Path => what the answer holds, queries today
        yield 'the staff list' => ['/list', 'Tento den se nehrály žádné hry.', 5];
        yield 'the public list' => ['/public/games', 'Dnes se nehrály žádné hry.', 2];
        yield 'the api list' => ['/api/games', '[]', 1];
    }

    #[Test]
    #[DataProvider('lists')]
    public function a_list_of_an_arena_without_games_is_empty(string $path, string $holds, int $queries): void {
        $page = PageProbe::get($path);

        self::assertSame(200, $page->status, $page->body);
        self::assertStringContainsString($holds, $page->body);
    }

    #[Test]
    #[DataProvider('lists')]
    public function an_empty_list_runs_no_more_queries_than_today(string $path, string $holds, int $queries): void {
        $page = PageProbe::get($path);

        self::assertCount($queries, $page->queries, implode("\n", $page->queries));
    }
}
