<?php

declare(strict_types=1);

namespace Tests\Integration;

use DateTimeImmutable;
use Dom\Element;
use Generator;
use Lsr\Caching\Cache;
use Lsr\Core\App;
use Lsr\Db\DB;
use Nette\Caching\Cache as NetteCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\InProcessClient;
use Tests\Support\Pages\PageGolden;
use Tests\Support\Pages\PageProbe;
use Tests\Support\Pages\PageText;
use Tests\Support\Pages\UsesPageWorld;

/**
 * Characterisation of the results page of a game and of the HTML of its print (what is sent to the PDF service) before
 * they read from query services (LAC-32): names, order, scores, teams, the winner, the hits table, the places of the
 * day and the best-of block, as recorded in `tests/Golden/pages/game-results/`.
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:integration`.
 */
final class ResultsPageTest extends TestCase
{
    use UsesPageWorld;

    /** The print templates of an installation, by their slugs */
    private const array TEMPLATES = ['default', 'graphical'];

    /**
     * Every language the application offers
     */
    private const array LANGUAGES = ['cs_CZ', 'en_US', 'de_DE', 'fr_FR', 'sk_SK', 'es_ES', 'uk_UA'];

    private static function games(): array {
        return [
            'evo5-team'      => 'evo5-0504013-pardubice-0154-1-dm',
            'evo5-bases'     => 'evo5-0504013-0957_archive-3-team-zakladny',
            'evo5-solo'      => 'evo5-0504011-0721_archive-2-solo-deathmach',
            'evo5-one-team'  => 'evo5-0504011-0035_archive-3-team-apokalypsa',
            'evo5-no-mode'   => 'evo5-0504010-0086_archive-3-team-csgo',
            'evo6-team'      => 'evo6-0602022-fs-0589-01-t-dm-13-bm',
            'evo6-solo'      => 'evo6-0602022-fs-0174-02-s-dm-bm',
            'evo6-no-team'   => 'evo6-0602022-0010-new-team-play',
            'evo6-survival'  => 'evo6-0602022-fs-0115-04-t-survival-bm',
            // One more than the ten games the results page lists
            'evo5-oldest'    => 'evo5-0504006-0615_archive-2-solo-dubstep',
        ];
    }

    protected function setUp(): void {
        parent::setUp();
        $this->world();
        // A game without a mode, as old records have it: the parser always finds one.
        DB::update('evo5_games', ['id_mode' => null, 'mode_name' => null], ['code = %s', $this->world()->code('evo5-no-mode')]);
    }

    public static function prints(): Generator {
        foreach (array_keys(self::games()) as $game) {
            foreach (self::TEMPLATES as $template) {
                yield $game . ' ' . $template => [$game, $template];
            }
        }
    }

    #[Group('golden')]
    #[Test]
    #[DataProvider('prints')]
    public function the_print_of_a_game_shows_what_it_showed(string $game, string $template): void {
        PageGolden::page('game-results/print-' . $game . '-' . $template, function () use ($game, $template): array {
            $page = $this->printPage($game, 'cs_CZ', $template);
            self::assertSame(200, $page->status, $page->body);
            return $this->world()->anonymise($this->printed($page));
        });
    }

    public static function languages(): Generator {
        foreach (self::LANGUAGES as $language) {
            foreach (self::TEMPLATES as $template) {
                yield $language . ' ' . $template => [$language, $template];
            }
        }
    }

    #[Group('golden')]
    #[Test]
    #[DataProvider('languages')]
    public function the_print_is_translated(string $language, string $template): void {
        PageGolden::page('game-results/print-' . $language . '-' . $template, function () use ($language, $template): array {
            $page = $this->printPage('evo5-bases', $language, $template);
            self::assertSame(200, $page->status, $page->body);
            return $this->world()->anonymise($this->printed($page));
        });
    }

    #[Test]
    public function the_print_shows_the_players_of_the_game_from_the_best_score_and_a_player_without_a_team(): void {
        foreach (['evo5-team', 'evo5-solo', 'evo6-team', 'evo6-no-team'] as $name) {
            $players = $this->world()->game($name)->players->getAll();
            usort($players, static fn ($a, $b): int => $b->score <=> $a->score);
            $expected = array_values(array_map(static fn ($player): string => $player->name, $players));

            $header = $this->printPage($name, 'cs_CZ', 'default')->document->querySelector('.results-players thead tr');
            self::assertNotNull($header, $name);
            $names = [];
            foreach (PageText::elements($header) as $cell) {
                $names[] = PageText::inline($cell);
            }
            self::assertSame($expected, array_slice($names, 1), $name);
        }

        $game = $this->world()->game('evo6-no-team');
        $without = array_values(array_filter($game->players->getAll(), static fn ($player): bool => $player->team === null));
        self::assertCount(1, $without, 'The fixture has a player without a team');
        self::assertContains(0, array_map(static fn ($player): int => $player->hits, $game->players->getAll()));
        self::assertCount(1, $this->world()->game('evo5-one-team')->teams->getAll());
        $stored = DB::select('evo5_games', '[id_mode], [mode_name]')->where('[code] = %s', $this->world()->code('evo5-no-mode'))
            ->fetch(cache: false);
        self::assertSame([null, null], [$stored?->id_mode, $stored?->mode_name]);
        $sheet = $this->printPage('evo5-no-mode', 'cs_CZ', 'default')->document->querySelector('.results-header');
        self::assertNotNull($sheet);
        self::assertContains('Herní mód: Team deathmatch', PageText::lines($sheet), 'A game without a mode is shown as a team deathmatch');
    }

    #[Test]
    public function a_player_without_a_team_is_printed_without_php_warnings(): void {
        $game = $this->world()->game('evo5-team');
        $teams = DB::select('evo5_players', '[id_player], [id_team]')->where('[id_game] = %i', $game->id)
            ->fetchPairs(cache: false);
        DB::update('evo5_players', ['id_team' => null], ['id_game = %i', $game->id]);
        $warnings = [];
        set_error_handler(static function (int $code, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        }, E_WARNING);
        try {
            $response = InProcessClient::send(
                'GET',
                '/results/' . $game->code . '/print/cs_CZ/1/1/default?html=1&nocache=1',
                headers: ['X-Requested-With' => null, 'Accept' => 'text/html'],
            );
        } finally {
            restore_error_handler();
            foreach ($teams as $player => $team) {
                DB::update('evo5_players', ['id_team' => $team], ['id_player = %i', $player]);
            }
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], array_values(array_unique($warnings)));
    }

    #[Group('golden')]
    #[Test]
    public function the_results_page_of_an_unknown_game_is_not_found(): void {
        $page = PageProbe::get('/results/unknown');

        self::assertSame(404, $page->status, $page->body);
        self::assertStringContainsString('stránka nenalezena', $page->body);
    }

    public static function resultPages(): Generator {
        yield 'the latest game' => ['latest', null];
        yield 'a listed game' => ['listed', 'evo5-bases'];
        yield 'a game older than the listed ten' => ['older', 'evo5-oldest'];
        yield 'a game without a mode' => ['no-mode', 'evo5-no-mode'];
    }

    #[Group('golden')]
    #[Test]
    #[DataProvider('resultPages')]
    public function the_results_page_lists_the_games_and_shows_the_selected_one(string $case, ?string $game): void {
        PageGolden::page('game-results/page-' . $case, function () use ($game): array {
            $page = PageProbe::get('/results' . ($game === null ? '' : '/' . $this->world()->code($game)));
            self::assertSame(200, $page->status, $page->body);
            return $this->world()->anonymise($this->resultsPage($page));
        });
    }

    #[Group('golden')]
    #[Test]
    public function the_print_of_the_last_game_is_the_one_of_the_game_played_latest_and_an_unknown_code_is_not_found(): void {
        $last = PageProbe::get('/results/last/print/cs_CZ/1/1/default?html=1&nocache=1');
        self::assertSame(200, $last->status, $last->body);
        self::assertSame(
            $this->printed($this->printPage('evo6-solo', 'cs_CZ', 'default'))['sheets'],
            $this->printed($last)['sheets'],
        );

        self::assertSame(404, PageProbe::get('/results/unknown/print?html=1')->status);
    }

    #[Group('golden')]
    #[Test]
    public function every_copy_of_the_print_is_a_sheet_of_its_own(): void {
        $path = '/results/' . $this->world()->code('evo5-solo') . '/print/cs_CZ/';
        $one = $this->printed(PageProbe::get($path . '1/1/default?html=1&nocache=1'))['sheets'];
        $three = $this->printed(PageProbe::get($path . '3/1/default?html=1&nocache=1'))['sheets'];

        self::assertCount(1, $one);
        self::assertSame([$one[0], $one[0], $one[0]], $three);
    }

    /**
     * An approved difference: arenas have games with a second, empty row of one of their teams. The legacy models keep a
     * game's teams by colour, so the empty row hides the team: its hits, shots and accuracy print as 0, and it counts
     * among the teams of the day. The migration drops such a row, and the print of the unified game is as if there were
     * none.
     */
    #[Group('golden')]
    #[Test]
    public function an_empty_second_row_of_a_team_hides_the_team_only_on_the_legacy_print(): void {
        $game = $this->world()->game('evo5-team');
        $team = DB::select('evo5_teams', '[id_game], [color], [name], [score], [position]')->where('[id_game] = %i', $game->id)
            ->orderBy('[id_team]')->fetch(cache: false);
        self::assertNotNull($team);
        $before = $this->printed($this->printPage('evo5-team', 'cs_CZ', 'default'))['sheets'];
        DB::insert('evo5_teams', (array) $team->toArray());
        $duplicate = DB::getInsertId();
        try {
            self::clearPageCache();
            $with = $this->printed($this->printPage('evo5-team', 'cs_CZ', 'default'))['sheets'];
        } finally {
            DB::delete('evo5_teams', ['[id_team] = %i', $duplicate]);
            self::clearPageCache();
        }

        if (PageGolden::unified()) {
            self::assertSame($before, $with);
            return;
        }
        $changed = array_values(array_diff($with[0], $before[0]));
        self::assertCount(2, $changed, implode("\n", $changed));
        // The teams played today, and the team's row: hits, score, accuracy and shots
        self::assertStringContainsString('3 týmy', $changed[0]);
        self::assertMatchesRegularExpression('/\| 0 \| [\d\x{a0} ]+ \| 0,00 % \| 0$/u', $changed[1]);
    }

    /**
     * An approved difference: arenas hold games stored twice (same start, same players with the same results). The
     * legacy print counts both copies in the games of the day and in the places; the migration keeps one.
     */
    #[Group('golden')]
    #[Test]
    public function a_game_stored_twice_counts_once_on_the_unified_print(): void {
        $game = $this->world()->game('evo5-team');
        $before = $this->printed($this->printPage('evo5-team', 'cs_CZ', 'default'))['sheets'];
        // Arenas that were upgraded have no unique key on the start, which a new installation has
        DB::query('ALTER TABLE [evo5_games] DROP INDEX [start]');
        try {
            $copy = $this->storeAgain((int) $game->id);
            try {
                self::clearPageCache();
                $with = $this->printed($this->printPage('evo5-team', 'cs_CZ', 'default'))['sheets'];
            } finally {
                DB::delete('evo5_games', ['[id_game] = %i', $copy]);
                self::clearPageCache();
            }
        } finally {
            DB::query('ALTER TABLE [evo5_games] ADD UNIQUE KEY [start] ([start])');
        }

        if (PageGolden::unified()) {
            self::assertSame($before, $with);
            return;
        }
        self::assertStringContainsString('2 hry', implode("\n", $with[0]));
        self::assertStringNotContainsString('2 hry', implode("\n", $before[0]));
    }

    /**
     * @return int The id of a copy of the EVO-5 game: its row with another code, its teams and players
     */
    private function storeAgain(int $id): int {
        $rows = static fn (string $table): array => array_map(
            static fn ($row): array => (array) $row->toArray(),
            array_values(DB::select($table, '*')->where('[id_game] = %i', $id)->fetchAll(cache: false)),
        );
        [$values] = $rows('evo5_games');
        unset($values['id_game']);
        DB::insert('evo5_games', ['code' => 'stored-twice'] + $values);
        $copy = DB::getInsertId();
        $teams = [];
        foreach ($rows('evo5_teams') as $team) {
            $old = $team['id_team'];
            unset($team['id_team']);
            DB::insert('evo5_teams', ['id_game' => $copy] + $team);
            $teams[$old] = DB::getInsertId();
        }
        foreach ($rows('evo5_players') as $player) {
            // `kd` is generated
            unset($player['id_player'], $player['kd']);
            $player['id_team'] = $teams[$player['id_team']] ?? null;
            DB::insert('evo5_players', ['id_game' => $copy] + $player);
        }
        return $copy;
    }

    public static function gamesTheLegacyPrintFailsOn(): Generator {
        yield 'a game without players' => ['none'];
        yield 'linked players who never shot' => ['never-shot'];
    }

    /** An approved difference: the legacy print answers these games with an error, the unified one prints them */
    #[Group('golden')]
    #[Test]
    #[DataProvider('gamesTheLegacyPrintFailsOn')]
    public function a_game_the_legacy_print_fails_on_is_printed_from_the_unified_tables(string $case): void {
        $code = 'broken-' . $case;
        $game = $this->world()->game('evo5-team');
        $row = DB::select('evo5_games', '*')->where('[id_game] = %i', $game->id)->fetch(cache: false);
        self::assertNotNull($row);
        $values = (array) $row->toArray();
        unset($values['id_game']);
        // Another start: a second game of the same start would not be migrated
        DB::insert('evo5_games', ['code' => $code, 'start' => new DateTimeImmutable('2001-02-03 04:05:06')] + $values);
        $id = DB::getInsertId();
        if ($case === 'never-shot') {
            foreach ([1, 2] as $vest) {
                DB::insert('evo5_players', ['id_game' => $id, 'name' => 'Twice', 'vest' => $vest, 'shots' => 0]);
            }
        }
        if ( ! PageGolden::unified()) {
            // The error ends the page's process before it can answer
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('The page probe failed');
        }
        try {
            self::clearPageCache();
            $page = PageProbe::get('/results/' . $code . '/print/cs_CZ/1/1/default?html=1&nocache=1');
        } finally {
            DB::delete('evo5_games', ['[id_game] = %i', $id]);
            self::clearPageCache();
        }

        self::assertSame(200, $page->status, $page->body);
    }

    /** The queries of a page from the legacy tables and from the unified ones */
    public static function queryCounts(): Generator {
        yield 'results page' => [124, 29, '/results', null];
        yield 'results page of a game older than the listed ten' => [125, 29, '/results/%s', 'evo5-oldest'];
        yield 'print evo5 team' => [101, 16, '/results/%s/print/cs_CZ/1/1/default?html=1&nocache=1', 'evo5-team'];
        yield 'print evo5 solo' => [116, 17, '/results/%s/print/cs_CZ/1/1/default?html=1&nocache=1', 'evo5-solo'];
        yield 'print evo6 team' => [92, 16, '/results/%s/print/cs_CZ/1/1/default?html=1&nocache=1', 'evo6-team'];
        yield 'print evo6 solo' => [62, 16, '/results/%s/print/cs_CZ/1/1/default?html=1&nocache=1', 'evo6-solo'];
        yield 'graphical print evo5 team' => [29, 14, '/results/%s/print/cs_CZ/1/1/graphical?html=1&nocache=1', 'evo5-team'];
        yield 'graphical print evo6 team' => [28, 14, '/results/%s/print/cs_CZ/1/1/graphical?html=1&nocache=1', 'evo6-team'];
    }

    #[Group('golden')]
    #[Test]
    #[DataProvider('queryCounts')]
    public function a_page_of_the_results_runs_no_more_queries_than_today(int $legacy, int $unified, string $path, ?string $game): void {
        $page = PageProbe::get($game === null ? $path : sprintf($path, $this->world()->code($game)));

        self::assertSame(200, $page->status, $page->body);
        self::assertCount(PageGolden::unified() ? $unified : $legacy, $page->queries, implode("\n", $page->queries));
    }

    private static function clearPageCache(): void {
        $cache = App::getService('cache');
        self::assertInstanceOf(Cache::class, $cache);
        $cache->clean([NetteCache::All => true]);
    }

    private function printPage(string $game, string $language, string $template): PageProbe {
        return PageProbe::get(
            '/results/' . $this->world()->code($game) . '/print/' . $language . '/1/1/' . $template . '?html=1&nocache=1',
        );
    }

    /**
     * Every printed sheet, without the random tip at its foot and the QR code.
     *
     * @return array{title: string, sheets: list<list<string>>}
     */
    private function printed(PageProbe $page): array {
        $sheets = [];
        foreach ($page->document->querySelectorAll('.container-print') as $sheet) {
            assert($sheet instanceof Element);
            $sheets[] = PageText::lines($sheet);
        }
        return ['title' => (string) $page->document->querySelector('title')?->textContent, 'sheets' => $sheets];
    }

    /** @return array<string, mixed> */
    private function resultsPage(PageProbe $page): array {
        $options = static function (string $select) use ($page): array {
            $list = [];
            foreach ($page->document->querySelectorAll($select . ' option') as $option) {
                assert($option instanceof Element);
                $list[] = ($option->hasAttribute('selected') ? '> ' : '') . $option->getAttribute('value') . ': '
                    . PageText::inline($option);
            }
            return $list;
        };
        $links = [];
        foreach ($page->document->querySelectorAll('a.print-btn') as $link) {
            assert($link instanceof Element);
            $links[] = PageText::inline($link) . ' ' . parse_url((string) $link->getAttribute('href'), PHP_URL_PATH);
        }
        $languages = [];
        foreach ($page->document->querySelectorAll('input[name=lang]') as $input) {
            assert($input instanceof Element);
            $languages[] = ($input->hasAttribute('checked') ? '> ' : '') . $input->getAttribute('value');
        }
        return [
            'games'     => $options('#selectGame'),
            'styles'    => $options('#selectStyle'),
            'templates' => $options('#selectTemplate'),
            'languages' => $languages,
            'print'     => $links,
            'preview'   => (string) $page->document->querySelector('#print-iframe')?->getAttribute('src'),
        ];
    }
}
