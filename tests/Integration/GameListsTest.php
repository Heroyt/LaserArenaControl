<?php

declare(strict_types=1);

namespace Tests\Integration;

use DateTimeImmutable;
use Dom\Element;
use Generator;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Pages\PageGolden;
use Tests\Support\Pages\PageProbe;
use Tests\Support\Pages\PageText;
use Tests\Support\Pages\UsesPageWorld;

/**
 * Characterisation of the lists of games before they read from query services (LAC-32): the staff's list of a day, the
 * public list and game page, and `GET /api/games` with its filters, sort keys and paging.
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:integration`.
 */
final class GameListsTest extends TestCase
{
    use UsesPageWorld;

    private const string DAY = '2022-09-18';

    private const string PUBLIC_DAY = '18. 9. 2022';

    private static function games(): array {
        return [
            'tma'        => 'evo5-0504013-0953_archive-3-team-tma',
            'survival'   => 'evo5-0504013-0954_archive-3-solo-survival',
            'bases'      => 'evo5-0504013-0957_archive-3-team-zakladny',
            // Its file names a group the database does not have: the import makes a new one, named after its start.
            'evo6'       => 'evo6-0602022-fs-0589-01-t-dm-13-bm',
            'unfinished' => 'evo5-0504011-0026_archive-3-team-csgo',
            'other-day'  => 'evo5-0504011-0035_archive-3-team-apokalypsa',
        ];
    }

    protected function setUp(): void {
        parent::setUp();
        $world = $this->world();
        // One day with both systems and a game that has not ended yet.
        DB::update(
            'evo6_games',
            ['start' => new DateTimeImmutable(self::DAY . ' 12:00:00'), 'end' => new DateTimeImmutable(self::DAY . ' 12:15:00')],
            ['code = %s', $world->code('evo6')],
        );
        DB::update(
            'evo5_games',
            ['start' => new DateTimeImmutable(self::DAY . ' 13:00:00'), 'end' => null],
            ['code = %s', $world->code('unfinished')],
        );
    }

    #[Group('golden')]
    #[Test]
    public function the_staff_list_shows_the_finished_games_of_a_day_from_the_latest(): void {
        PageGolden::page('lists/staff-day', function (): array {
            $page = PageProbe::get('/list?date=' . self::DAY);
            self::assertSame(200, $page->status, $page->body);
            return $this->world()->anonymise($this->staffList($page));
        });
    }

    #[Test]
    #[Group('golden')]
    public function the_calendar_of_the_staff_list_counts_the_finished_games_of_every_day(): void {
        PageGolden::page('lists/staff-calendar', function (): array {
            // A day without games: the page asks the database for nothing else that depends on them
            $page = PageProbe::get('/list?date=2022-09-19');
            self::assertSame(200, $page->status, $page->body);
            // The unified run also has the two statements of the savepoint whole games are read in
            self::assertCount(PageGolden::unified() ? 7 : 5, $page->queries, implode("\n", $page->queries));
            return $this->calendar($page);
        });
    }

    #[Group('golden')]
    #[Test]
    public function the_public_list_shows_the_finished_games_of_a_day_from_the_latest(): void {
        PageGolden::page('lists/public-day', function (): array {
            $page = PageProbe::get('/public/games?date=' . self::DAY);

            self::assertSame(200, $page->status, $page->body);
            $rows = [];
            foreach ($page->document->querySelectorAll('table tbody tr') as $row) {
                assert($row instanceof Element);
                $rows[] = [
                    'results' => parse_url((string) $row->querySelector('a.btn-info')?->getAttribute('href'), PHP_URL_PATH),
                    'cells'   => array_map(PageText::inline(...), array_slice(PageText::elements($row), 1)),
                ];
            }
            self::assertStringContainsString(self::PUBLIC_DAY, $page->body);
            return $this->world()->anonymise([
                'heading' => PageText::inline($this->element($page, 'h2.mt-5')),
                'rows'    => $rows,
            ]);
        });
    }

    public static function days(): Generator {
        yield 'the staff list of a day without games' => ['/list?date=2022-09-19', 'Tento den se nehrály žádné hry.'];
        yield 'the staff list of today' => ['/list', 'Tento den se nehrály žádné hry.'];
        yield 'the public list of a day without games' => ['/public/games?date=2022-09-19', 'Dnes se nehrály žádné hry.'];
        yield 'the public list of today' => ['/public/games', 'Dnes se nehrály žádné hry.'];
    }

    #[Group('golden')]
    #[Test]
    #[DataProvider('days')]
    public function a_list_of_a_day_without_games_says_so(string $path, string $message): void {
        $page = PageProbe::get($path);

        self::assertSame(200, $page->status, $page->body);
        self::assertStringContainsString($message, $page->body);
        self::assertNull($page->document->querySelector('table tbody tr'));
    }

    #[Group('golden')]
    #[Test]
    public function the_public_page_of_a_game_links_its_results_and_an_unknown_code_is_not_found(): void {
        PageGolden::page('lists/public-game', function (): array {
            $page = PageProbe::get('/public/games/' . $this->world()->code('tma'));

            self::assertSame(200, $page->status, $page->body);
            self::assertSame(
                '<liga>/g/<tma>?iframe=1',
                $this->world()->anonymise([(string) $page->document->querySelector('iframe')?->getAttribute('src')])[0],
            );
            $content = $this->element($page, 'iframe')->parentElement;
            self::assertNotNull($content);
            self::assertSame(404, PageProbe::get('/public/games/unknown')->status);
            return $this->world()->anonymise(PageText::lines($content));
        });
    }

    #[Test]
    public function the_public_page_for_a_new_game_opens_and_links_the_league_and_the_music(): void {
        $page = PageProbe::get('/public');

        self::assertSame(200, $page->status, $page->body);
        foreach (['/public/liga', '/public/music'] as $path) {
            self::assertNotNull($page->document->querySelector('a[href$="' . $path . '"]'), $path);
        }
    }

    #[Group('golden')]
    #[Test]
    public function the_api_refuses_an_order_it_does_not_know(): void {
        foreach (['orderBy=name', 'orderBy=name&expand=1'] as $query) {
            $page = PageProbe::get('/api/games?' . $query, ajax: true);

            self::assertSame(400, $page->status, $page->body);
            self::assertStringContainsString('orderBy', $page->body);
        }
    }

    public static function apiFilters(): Generator {
        // Query => the games it answers with, in any order
        $finished = ['tma', 'survival', 'bases', 'evo6', 'other-day'];
        $day = ['tma', 'survival', 'bases', 'evo6', 'unfinished'];
        yield 'everything' => ['', [...$finished, 'unfinished']];
        // The parameter is called `excludeFinished`, and leaves out the games that are *not* finished.
        yield 'finished only' => ['excludeFinished=1', $finished];
        yield 'a day' => ['date=' . self::DAY, $day];
        yield 'a day, finished only' => ['date=' . self::DAY . '&excludeFinished=1', ['tma', 'survival', 'bases', 'evo6']];
        yield 'a day without games' => ['date=2022-09-19', []];
        yield 'evo6' => ['system=evo6', ['evo6']];
        yield 'evo5 of a day' => ['system=evo5&date=' . self::DAY, ['tma', 'survival', 'bases', 'unfinished']];
        yield 'an unknown system' => ['system=laserforce', []];
        yield 'a limit of nothing is no limit' => ['limit=0', [...$finished, 'unfinished']];
    }

    /** @param list<string> $games */
    #[Group('golden')]
    #[Test]
    #[DataProvider('apiFilters')]
    public function the_api_lists_the_games_its_filters_ask_for(string $query, array $games): void {
        $listed = $this->listed($query);

        sort($games);
        sort($listed);
        self::assertSame($games, $listed);
    }

    public static function apiOrders(): Generator {
        // Query => the games in the order they come
        yield 'start' => ['orderBy=start', ['other-day', 'tma', 'survival', 'bases', 'evo6', 'unfinished']];
        yield 'start, descending' => ['orderBy=start&desc=1', ['unfinished', 'evo6', 'bases', 'survival', 'tma', 'other-day']];
        // A game that has not ended comes first.
        yield 'end' => ['orderBy=end', ['unfinished', 'other-day', 'tma', 'survival', 'bases', 'evo6']];
        yield 'end, descending' => ['orderBy=end&desc=1', ['evo6', 'bases', 'survival', 'tma', 'other-day', 'unfinished']];
        yield 'the first page' => ['orderBy=start&limit=2', ['other-day', 'tma']];
        yield 'the second page' => ['orderBy=start&limit=2&offset=2', ['survival', 'bases']];
        yield 'the last page' => ['orderBy=start&limit=4&offset=4', ['evo6', 'unfinished']];
        yield 'past the last page' => ['orderBy=start&limit=2&offset=6', []];
    }

    /** @param list<string> $games */
    #[Group('golden')]
    #[Test]
    #[DataProvider('apiOrders')]
    public function the_api_sorts_and_pages_the_games(string $query, array $games): void {
        self::assertSame($games, $this->listed($query));
    }

    public static function apiKeys(): Generator {
        // The sort keys whose values are not the same from run to run
        foreach (['code', 'id_game'] as $key) {
            yield $key => [$key, false];
            yield $key . ', descending' => [$key, true];
        }
    }

    #[Group('golden')]
    #[Test]
    #[DataProvider('apiKeys')]
    public function the_api_sorts_by_code_and_id(string $key, bool $desc): void {
        $values = array_column($this->json('orderBy=' . $key . ($desc ? '&desc=1' : '')), $key);

        self::assertCount(6, $values);
        $sorted = $values;
        usort($sorted, static fn (int|string $a, int|string $b): int => ($desc ? -1 : 1) * ($a <=> $b));
        self::assertSame($sorted, $values);
    }

    #[Group('golden')]
    #[Test]
    public function the_api_answers_with_the_rows_of_the_games(): void {
        PageGolden::page('lists/api-rows', function (): array {
            $rows = $this->json('orderBy=start');
            foreach ($rows as &$row) {
                // Ids and codes are not the same from run to run.
                unset($row['id_game'], $row['id_mode']);
            }
            unset($row);
            return $this->world()->anonymise($rows);
        });
    }

    #[Group('golden')]
    #[Test]
    public function the_api_answers_with_whole_games_when_asked_to_expand(): void {
        PageGolden::page('lists/api-expanded', function (): array {
            $games = [];
            foreach ($this->json('expand=1&orderBy=start&limit=2') as $game) {
                $players = [];
                foreach ($game['players'] as $player) {
                    $players[] = [$player['name'], $player['vest'], $player['score'], $player['position']];
                }
                usort($players, static fn (array $a, array $b): int => $a[1] <=> $b[1]);
                $keys = array_keys($game);
                sort($keys);
                $games[] = ['code' => $game['code'], 'keys' => $keys, 'players: name, vest, score, position' => $players];
            }
            return $this->world()->anonymise($games);
        });
    }

    #[Group('golden')]
    #[Test]
    public function the_api_answers_with_the_game_of_a_code_and_does_not_know_others(): void {
        // Approved difference: the unified tables keep no remaining lives of games before April 2025, when the
        // legacy column came; it holds 0 for them in an arena. These games are imported now from older files, so they are
        // given what an arena of their time holds.
        foreach (['tma' => 'evo5', 'evo6' => 'evo6'] as $name => $system) {
            DB::update(
                $system . '_players',
                ['lives_rest' => 0],
                ['id_game = %i', $this->world()->game($name)->id],
            );
        }
        PageGolden::page('lists/api-game', function (): array {
            $games = [];
            foreach (['tma', 'evo6'] as $name) {
                $page = PageProbe::get('/api/games/' . $this->world()->code($name), ajax: true);
                self::assertSame(200, $page->status, $page->body);
                $games[$name] = $this->withoutRunValues(json_decode($page->body, true, flags: JSON_THROW_ON_ERROR));
            }
            $unknown = PageProbe::get('/api/games/unknown', ajax: true);
            self::assertSame(404, $unknown->status, $unknown->body);
            self::assertStringContainsString('Game not found', $unknown->body);
            return $this->world()->anonymise($games);
        });
    }

    /**
     * Ids of stored rows, the paths and times of an import and the id of the group it made differ from run to run. They
     * are replaced, not left out, so that a missing value still differs.
     *
     * @param array<array-key, mixed> $data
     * @param list<string> $keys The keys whose values differ from run to run
     * @return array<array-key, mixed>
     */
    private function withoutRunValues(array $data, array $keys = ['id', 'fileTime', 'importTime', 'resultsFile']): array {
        foreach ($data as $key => $value) {
            // The mode is stored apart from the games: its id is the same in every run
            if ($key === 'mode' || $value === null) {
                continue;
            }
            if (in_array($key, $keys, true)) {
                $data[$key] = '<' . $key . '>';
            } elseif (is_array($value)) {
                // A hit names its two players by their ids
                $data[$key] = $this->withoutRunValues($value, $key === 'hitPlayers' ? [...$keys, 'shot', 'target'] : $keys);
            }
        }
        return $data;
    }

    public static function queryCounts(): Generator {
        // Path => queries from the legacy tables, and from the unified ones. Whole games are read in a transaction, a
        // savepoint inside the second run's: two statements, which is all a day without games costs more.
        // The `evo6` game is in a group: its name is read for the list, the players' skill in it for the whole games.
        yield 'the staff list of a day' => ['/list?date=' . self::DAY, 66, 23];
        yield 'the staff list of a day without games' => ['/list?date=2022-09-19', 5, 7];
        yield 'the public list of a day' => ['/public/games?date=' . self::DAY, 61, 18];
        yield 'the public list of a day without games' => ['/public/games?date=2022-09-19', 2, 4];
        yield 'the public page of a game' => ['/public/games/{tma}', 18, 12];
        yield 'the api list' => ['/api/games', 1, 1];
        yield 'the api list, expanded' => ['/api/games?expand=1', 155, 52];
        yield 'the api game' => ['/api/games/{tma}', 30, 16];
    }

    #[Group('golden')]
    #[Test]
    #[DataProvider('queryCounts')]
    public function a_list_runs_no_more_queries_than_today(string $path, int $legacy, int $unified): void {
        $page = PageProbe::get(str_replace('{tma}', $this->world()->code('tma'), $path));

        self::assertSame(200, $page->status, $page->body);
        self::assertCount(PageGolden::unified() ? $unified : $legacy, $page->queries, implode("\n", $page->queries));
    }

    /** @return list<array<string, mixed>> */
    private function json(string $query): array {
        $page = PageProbe::get('/api/games?' . $query, ajax: true);
        self::assertSame(200, $page->status, $page->body);
        /** @var list<array<string, mixed>> $games */
        $games = array_values(json_decode($page->body, true, flags: JSON_THROW_ON_ERROR));
        return $games;
    }

    /** @return list<string> The games of the answer, by their names in the world */
    private function listed(string $query): array {
        $names = [];
        foreach (array_keys(self::games()) as $name) {
            $names[$this->world()->code($name)] = $name;
        }
        return array_map(static fn (array $game): string => $names[$game['code']], $this->json($query));
    }

    private function element(PageProbe $page, string $selector): Element {
        $element = $page->document->querySelector($selector);
        self::assertInstanceOf(Element::class, $element, $selector);
        return $element;
    }

    /** @return array<string, mixed> */
    private function staffList(PageProbe $page): array {
        $rows = [];
        foreach ($page->document->querySelectorAll('table tbody tr') as $row) {
            assert($row instanceof Element);
            $cells = PageText::elements($row);
            $players = [];
            foreach (PageText::elements($cells[3]) as $player) {
                preg_match('/bg-(\S+)/', (string) $player->getAttribute('class'), $colour);
                $players[] = PageText::inline($player) . ' | ' . $player->getAttribute('title') . ' | ' . ($colour[1] ?? '');
            }
            $rows[] = [
                'game'    => $row->querySelector('.game-select-check')?->getAttribute('value'),
                'time'    => PageText::inline($cells[1]),
                'mode'    => PageText::inline($cells[2]),
                'players' => $players,
            ];
        }
        $actions = [];
        foreach ($page->document->querySelectorAll('table tbody tr:first-child td:last-child .d-lg-flex [title]') as $action) {
            assert($action instanceof Element);
            $actions[] = (string) $action->getAttribute('title');
        }
        return [
            'date'                 => $this->element($page, '#date')->getAttribute('value'),
            'games of every day'   => $this->calendar($page),
            'actions of every row' => $actions,
            'rows'                 => $rows,
        ];
    }

    /** @return array<string, int> The games of every day the calendar of the staff list marks */
    private function calendar(PageProbe $page): array {
        /** @var array<string, int> $days */
        $days = json_decode(
            (string) $this->element($page, '.date-picker')->getAttribute('data-events'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        return $days;
    }
}
