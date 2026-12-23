<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\DisposableDatabase;
use Tests\Support\Pages\PageProbe;
use Tests\Support\Pages\PageText;
use Tests\Support\Pages\PageWorld;

/**
 * The results page before any game was played (LAC-32). Needs an installed database without games, made for tests, and
 * Redis; run with `composer test:integration`.
 */
final class ResultsPageWithoutGamesTest extends TestCase
{
    use DisposableDatabase;

    private ?PageProbe $page = null;

    protected function setUp(): void {
        parent::setUp();
        $this->requireDisposableDatabase();
        if (PageWorld::hasGames()) {
            self::markTestSkipped('The page tests need a database without games.');
        }
        $this->page = PageProbe::get('/results');
    }

    #[Test]
    public function the_results_page_says_no_game_was_played(): void {
        self::assertNotNull($this->page);
        self::assertSame(200, $this->page->status, $this->page->body);
        $content = $this->page->document->querySelector('.content') ?? $this->page->document->body;
        self::assertNotNull($content);
        self::assertContains('Nebyly odehrány žádné hry. :(', PageText::lines($content));
    }

    #[Test]
    public function the_empty_results_page_runs_no_more_queries_than_today(): void {
        self::assertNotNull($this->page);
        self::assertCount(4, $this->page->queries, implode("\n", $this->page->queries));
    }
}
