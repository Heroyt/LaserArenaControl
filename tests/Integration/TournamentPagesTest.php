<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Competition\Models\Game;
use App\Competition\Models\GameTeam;
use App\Competition\Models\Group as MatchGroup;
use App\Competition\Models\Player;
use App\Competition\Models\Progression;
use App\Competition\Models\Team;
use App\Competition\Models\Tournament;
use App\Gate\Logic\ScreenTriggerType;
use App\Gate\Models\GateScreenModel;
use DateTimeImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Pages\GateTypes;
use Tests\Support\Pages\PageGolden;
use Tests\Support\Pages\PageProbe;
use Tests\Support\Pages\PageText;
use Tests\Support\Pages\PageWorld;
use Tests\Support\Pages\UsesPageWorld;

/**
 * The pages of a running tournament that read the games its matches were played as: the results, the page of a match,
 * the pairing tools and the draw.
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:db`.
 */
final class TournamentPagesTest extends TestCase
{
    use UsesPageWorld {
        tearDownAfterClass as destroyWorld;
    }

    private const string DAY = '2022-09-18';

    /**
     * @var array{
     *     tournament:int,
     *     matches:array<string,int>,
     *     teams:array<int,string>,
     *     slots:array<int,string>,
     *     players:array<int,string>
     * }|null
     */
    private static ?array $cup = null;

    private static function games(): array {
        return [
            // Played by the first two matches, their first players are the entrants of the tournament
            'tma'     => 'evo5-0504013-0953_archive-3-team-tma',
            'bases'   => 'evo5-0504013-0957_archive-3-team-zakladny',
            // The same day, no match points to them: the pairing tools offer them
            'evo6'    => 'evo6-0602022-fs-0115-04-t-survival-bm',
            'unpaired' => 'evo5-0504009-0063_archive-1-team-narozeniny',
        ];
    }

    public static function tearDownAfterClass(): void {
        if (self::$cup !== null) {
            DB::delete(Tournament::TABLE, ['[id_tournament] = %i', self::$cup['tournament']]);
            self::$cup = null;
        }
        self::destroyWorld();
    }

    protected function setUp(): void {
        parent::setUp();
        $this->world();
        PageWorld::idleArena();
        self::$cup ??= $this->arrange();
    }

    #[Group('golden')]
    #[Test]
    public function the_results_of_a_tournament_rank_its_entrants_by_their_games(): void {
        PageGolden::page('tournament-pages/results', function (): array {
            $page = $this->get('/tournament/' . self::$cup['tournament'] . '/results');

            self::assertQueries(PageGolden::unified() ? 22 : 29, $page);
            return $this->read($page->document);
        });
    }

    /**
     * The database gives the grouped rows of the legacy tables no promised order; the unified tables list entrants with
     * equal numbers by their id.
     */
    #[Group('golden')]
    #[Test]
    public function entrants_with_equal_numbers_are_all_ranked_and_in_a_fixed_order_with_the_unified_tables(): void {
        $players = array_keys(self::$cup['players'] ?? []);
        $before = DB::select('evo5_players', '[id_player], [hits_own]')->where('[id_tournament_player] IN %in', $players)->fetchPairs(cache: false);
        DB::update('evo5_players', ['hits_own' => 0], ['[id_tournament_player] IN %in', $players]);
        try {
            $text = $this->read($this->get('/tournament/' . (self::$cup['tournament'] ?? 0) . '/results')->document)['text'];
        } finally {
            foreach ($before as $id => $hits) {
                DB::update('evo5_players', ['hits_own' => $hits], ['[id_player] = %i', $id]);
            }
        }

        // The last ranking of the page is that of the hits of the own team
        $ranked = [];
        foreach (array_slice($text, -count($players) - 2) as $line) {
            if (preg_match('/^\d+\. \| (.+) \| 0$/', $line, $match) === 1) {
                $ranked[] = $match[1];
            }
        }
        $entrants = array_values(self::$cup['players'] ?? []);
        if (PageGolden::unified()) {
            self::assertSame($entrants, $ranked);
        } else {
            self::assertEqualsCanonicalizing($entrants, $ranked);
        }
    }

    #[Group('golden')]
    #[Test]
    public function the_page_of_a_played_match_shows_its_result(): void {
        // Match, queries with the legacy tables, queries with the unified ones
        foreach ([['tma', '10:00', 46, 32], ['bases', '10:30', 43, 32]] as [$name, $time, $legacy, $unified]) {
            PageGolden::page('tournament-pages/play-' . $name, function () use ($time, $legacy, $unified): array {
                $page = $this->get('/tournament/' . self::$cup['tournament'] . '/play/' . self::$cup['matches'][$time]);

                self::assertQueries(PageGolden::unified() ? $unified : $legacy, $page);
                return $this->read($page->document);
            });
        }
    }

    #[Group('golden')]
    #[Test]
    public function a_match_answers_its_result_once_it_was_played(): void {
        PageGolden::page('tournament-pages/play-results', function (): array {
            $queries = PageGolden::unified()
                ? ['10:00' => 24, '10:30' => 24, '11:00' => 2, '11:30' => 3]
                : ['10:00' => 39, '10:30' => 36, '11:00' => 2, '11:30' => 3];
            $answers = [];
            foreach (self::$cup['matches'] ?? [] as $time => $match) {
                $page = $this->get('/tournament/' . self::$cup['tournament'] . '/play/' . $match . '/results');
                $answer = json_decode($page->body, true, flags: JSON_THROW_ON_ERROR);
                self::assertIsArray($answer);
                $answers[$time] = ['status' => $answer['status']] + (isset($answer['view'])
                    ? $this->read(HTMLDocument::createFromString((string) $answer['view'], LIBXML_NOERROR))
                    : []);
                self::assertQueries($queries[$time], $page);
            }
            return $answers;
        });
    }

    #[Group('golden')]
    #[Test]
    public function the_refreshed_result_of_a_match_offers_the_gate_actions_of_its_page(): void {
        $gates = GateTypes::create(['vests']);
        try {
            $screen = GateScreenModel::get((int) DB::select(GateScreenModel::TABLE, 'MAX([id_screen])')->fetchSingle(false));
            self::assertTrue($screen->setTrigger(ScreenTriggerType::CUSTOM)->setTriggerValue('page-test-event')->save());
            $path = '/tournament/' . (self::$cup['tournament'] ?? 0) . '/play/' . (self::$cup['matches']['10:00'] ?? 0);

            $page = $this->get($path)->document;
            $refreshed = json_decode($this->get($path . '/results')->body, true, flags: JSON_THROW_ON_ERROR);
            $view = HTMLDocument::createFromString((string) ($refreshed['view'] ?? ''), LIBXML_NOERROR);

            foreach ([$page, $view] as $document) {
                self::assertCount(1, $document->querySelectorAll('[data-event="page-test-event"]'));
            }
        } finally {
            $gates->destroy();
        }
    }

    #[Group('golden')]
    #[Test]
    public function the_pairing_tools_offer_the_games_no_match_points_to(): void {
        PageGolden::page('tournament-pages/ops', function (): array {
            $base = '/tournament/' . self::$cup['tournament'] . '/ops';
            $pages = [];
            $cases = [
                // Chosen game, queries with the legacy tables, queries with the unified ones
                'nothing chosen' => [null, 54, 28],
                'a paired game'  => ['tma', 77, 39],
                'a free game'    => ['unpaired', 56, 39],
            ];
            foreach ($cases as $case => [$name, $legacy, $unified]) {
                $page = $this->get(
                    $name === null
                        ? $base
                        : $base . '?result=' . $this->world()->code($name) . '&tournament_game=' . self::$cup['matches']['10:00'],
                );
                $pages[$case] = $this->read($page->document);
                self::assertQueries(PageGolden::unified() ? $unified : $legacy, $page);
            }
            return $pages;
        });
    }

    #[Group('golden')]
    #[Test]
    public function every_page_shows_a_match_whose_game_is_gone_as_one_not_played(): void {
        $base = '/tournament/' . (self::$cup['tournament'] ?? 0);
        $match = self::$cup['matches']['11:30'] ?? 0;
        $gates = GateTypes::create(GateTypes::TOURNAMENT_SCREENS);
        try {
            // get() asserts that the page answered
            foreach (['', '/rozlos', '/results', '/ops', '/teams', '/players', '/play', '/play/list'] as $page) {
                $this->get($base . $page);
            }
            $this->get('/tournament');
            $this->get($base . '/ops?result=g-page-test-gone&tournament_game=' . $match);
            foreach (GateTypes::TOURNAMENT_SCREENS as $screen) {
                $this->get($base . '/gate/' . GateTypes::slug($screen));
            }
        } finally {
            $gates->destroy();
        }

        // Its own page offers to load and play it, and shows no result
        $page = $this->get($base . '/play/' . $match)->document;
        self::assertNotNull($page->querySelector('#tournament-settings'));
        self::assertNull($page->querySelector('#results'));
        self::assertNull($page->querySelector('#reset-game'));
        $answer = json_decode($this->get($base . '/play/' . $match . '/results')->body, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['status' => 'not yet finished'], $answer);
    }

    #[Group('golden')]
    #[Test]
    public function the_draw_locks_the_matches_that_were_played(): void {
        PageGolden::page('tournament-pages/rozlos', function (): array {
            $page = $this->get('/tournament/' . self::$cup['tournament'] . '/rozlos');

            self::assertQueries(PageGolden::unified() ? 27 : 78, $page);
            return $this->read($page->document) + [
                'disabled' => count($page->document->body->querySelectorAll('select[disabled]')),
            ];
        });
    }

    private function get(string $path): PageProbe {
        $page = PageProbe::get($path, ajax: true);
        self::assertSame(200, $page->status, $page->body);
        return $page;
    }

    private static function assertQueries(int $count, PageProbe $page): void {
        self::assertCount($count, $page->queries, implode("\n", $page->queries));
    }

    /**
     * The text of a page and what its form controls hold. Ids differ from run to run: they are replaced by what they
     * stand for.
     *
     * @return array{text:list<string>,controls:list<string>}
     */
    private function read(HTMLDocument $document): array {
        self::assertNotNull(self::$cup);
        $controls = [];
        foreach ($document->querySelectorAll('input, select option') as $element) {
            assert($element instanceof Element);
            $select = $element->closest('select');
            $name = (string) ($select ?? $element)->getAttribute('name');
            $value = (string) $element->getAttribute('value');
            $class = (string) $element->getAttribute('class');
            $team = (string) $element->getAttribute('data-team');
            $value = match (true) {
                $name === 'tournament_game' => (string) (array_flip(self::$cup['matches'])[(int) $value] ?? $value),
                str_starts_with($name, 'team_map') => self::$cup['slots'][(int) $value] ?? $value,
                str_starts_with($name, 'player_map') => self::$cup['players'][(int) $value] ?? $value,
                default => $value,
            };
            if ($team !== '') {
                $team = str_contains($class, 'team-bonus')
                    ? self::$cup['teams'][(int) $team] ?? $team
                    : self::$cup['slots'][(int) $team] ?? $team;
            }
            if ($element->getAttribute('type') === 'hidden' && $name === 'tournament_game') {
                $value = (string) (array_flip(self::$cup['matches'])[(int) $value] ?? $value);
            }
            if (preg_match('/^points\[(\d+)]$/', $name, $match) === 1) {
                $name = 'points[' . (self::$cup['teams'][(int) $match[1]] ?? $match[1]) . ']';
            }
            $name = (string) preg_replace('/\[\d+]/', '[#]', $name);
            if ($name === '' && $team === '' && $value === '') {
                continue;
            }
            $flags = '';
            foreach (['selected', 'checked', 'disabled'] as $flag) {
                $flags .= $element->hasAttribute($flag) ? ' ' . $flag : '';
            }
            // Choices a reader does not change are many and the same on every page
            if ($element->localName === 'option' && preg_match('/^(tournament_game|result|team_map|player_map)/', $name) !== 1) {
                continue;
            }
            $controls[] = trim($name . ' = ' . $value . ($team === '' ? '' : ' of ' . $team) . $flags);
        }

        assert($document->body !== null);
        $text = array_map(
            static fn (string $line): string => (string) preg_replace('/\bG\d+\b/', 'G#', $line),
            PageText::lines($document->body),
        );

        return $this->world()->anonymise(['text' => $text, 'controls' => $controls]);
    }

    /**
     * Three teams of two, three matches of two teams each: two played, one to come; a fourth match points to a game
     * that is gone.
     *
     * @return array{tournament:int,matches:array<string,int>,teams:array<int,string>,slots:array<int,string>,players:array<int,string>}
     */
    private function arrange(): array {
        $world = $this->world();
        foreach (['tma' => '10:00', 'bases' => '10:30', 'unpaired' => '11:30', 'evo6' => '12:00'] as $name => $time) {
            $start = new DateTimeImmutable(self::DAY . ' ' . $time);
            DB::update(
                $name === 'evo6' ? 'evo6_games' : 'evo5_games',
                ['start' => $start, 'end' => $start->modify('+15 minutes')],
                ['[code] = %s', $world->code($name)],
            );
        }

        DB::insert(Tournament::TABLE, ['name' => 'Page test cup', 'format' => 'TEAM', 'start' => new DateTimeImmutable(self::DAY . ' 10:00')]);
        $tournament = DB::getInsertId();

        $teams = [];
        $players = [];
        $names = [];
        foreach (['Page test red' => 3, 'Page test green' => 1, 'Page test blue' => 0] as $name => $points) {
            DB::insert(Team::TABLE, ['id_tournament' => $tournament, 'name' => $name, 'points' => $points]);
            $team = DB::getInsertId();
            $teams[] = $team;
            $names[$team] = $name;
        }
        $nicknames = [];
        foreach ($teams as $number => $team) {
            foreach ([1, 2] as $member) {
                $nickname = 'Entrant ' . ($number + 1) . '.' . $member;
                DB::insert(Player::TABLE, [
                    'id_tournament' => $tournament,
                    'id_team'       => $team,
                    'nickname'      => $nickname,
                    'captain'       => $member === 1,
                    'sub'           => false,
                ]);
                $players[] = DB::getInsertId();
                $nicknames[DB::getInsertId()] = $nickname;
            }
        }

        $groups = [];
        foreach (['Page test group', 'Page test final'] as $name) {
            DB::insert(MatchGroup::TABLE, ['id_tournament' => $tournament, 'name' => $name]);
            $groups[] = DB::getInsertId();
        }
        DB::insert(Progression::TABLE, [
            'id_tournament' => $tournament,
            'id_group_from' => $groups[0],
            'id_group_to'   => $groups[1],
            'start'         => 0,
            'length'        => 2,
            'keys'          => '[0,1]',
        ]);

        // The results the two played games were imported with: teams by their order, the first players of each
        $sides = ['tma' => [0, 1], 'bases' => [1, 2]];
        foreach ($sides as $name => $pair) {
            $game = (int) DB::select('evo5_games', '[id_game]')->where('[code] = %s', $world->code($name))->fetchSingle(false);
            $gameTeams = array_values(DB::select('evo5_teams', '[id_team]')->where('[id_game] = %i', $game)->orderBy('[color]')->fetchPairs(cache: false));
            foreach ($pair as $index => $team) {
                DB::update('evo5_teams', ['id_tournament_team' => $teams[$team]], ['[id_team] = %i', $gameTeams[$index]]);
            }
            $gamePlayers = array_values(DB::select('evo5_players', '[id_player]')->where('[id_game] = %i', $game)->orderBy('[vest]')->limit(count($players))->fetchPairs(cache: false));
            foreach ($gamePlayers as $index => $id) {
                // Apart from each other: the pages give players with equal numbers no defined order
                DB::update('evo5_players', ['id_tournament_player' => $players[$index], 'hits_own' => $index], ['[id_player] = %i', $id]);
            }
        }

        // One entrant also played a game of the other system
        $evo6 = (int) DB::select('evo6_players', '[id_player]')
            ->join('evo6_games', 'g')
            ->on('[g.id_game] = [evo6_players.id_game]')
            ->where('[g.code] = %s', $world->code('evo6'))
            ->orderBy('[vest]')
            ->fetchSingle(false);
        DB::update('evo6_players', ['id_tournament_player' => $players[0]], ['[id_player] = %i', $evo6]);

        $matches = [];
        $slots = [];
        $schedule = [
            ['10:00', 'tma', 0, [[0, 1200, 3], [1, 800, 0]]],
            ['10:30', 'bases', 0, [[1, 900, 1], [2, 900, 1]]],
            ['11:00', null, 0, [[0, null, null], [2, null, null]]],
            ['11:30', 'gone', 1, [[0, null, null], [1, null, null]]],
        ];
        foreach ($schedule as [$time, $played, $group, $slotsOfMatch]) {
            DB::insert(Game::TABLE, [
                'id_tournament' => $tournament,
                'id_group'      => $groups[$group],
                'code'          => match ($played) {
                    null    => null,
                    'gone'  => 'g-page-test-gone',
                    default => $world->code($played),
                },
                'start'         => new DateTimeImmutable(self::DAY . ' ' . $time),
            ]);
            $match = DB::getInsertId();
            $matches[$time] = $match;
            foreach ($slotsOfMatch as $key => [$team, $score, $points]) {
                DB::insert(GameTeam::TABLE, [
                    'id_game' => $match,
                    'key'     => $key,
                    'id_team' => $teams[$team],
                    'score'   => $score,
                    'points'  => $points,
                ]);
                $slots[DB::getInsertId()] = $time . ' slot ' . $key;
            }
        }

        return ['tournament' => $tournament, 'matches' => $matches, 'teams' => $names, 'slots' => $slots, 'players' => $nicknames];
    }
}
