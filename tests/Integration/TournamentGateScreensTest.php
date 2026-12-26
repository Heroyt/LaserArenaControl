<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Competition\Models\Game;
use App\Competition\Models\GameTeam;
use App\Competition\Models\Player;
use App\Competition\Models\Team;
use App\Competition\Models\Tournament;
use DateTimeImmutable;
use Generator;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\DataProvider;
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
 * Characterisation of the gate screens of a tournament before they read from query services (LAC-32): each screen with
 * a tournament of three teams, two games played and one to come, and with a tournament that has nothing yet.
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:integration`.
 */
final class TournamentGateScreensTest extends TestCase
{
    use UsesPageWorld {
        tearDownAfterClass as destroyWorld;
    }

    private static ?GateTypes $gates = null;

    /** @var array{full?: int, empty?: int} */
    private static array $tournaments = [];

    private static function games(): array {
        // Their first players are the players of the tournament: the statistics of the players read their results.
        return [
            'first'  => 'evo5-0504013-0953_archive-3-team-tma',
            'second' => 'evo5-0504013-0957_archive-3-team-zakladny',
        ];
    }

    public static function tearDownAfterClass(): void {
        self::$gates?->destroy();
        self::$gates = null;
        foreach (self::$tournaments as $id) {
            DB::delete(Tournament::TABLE, ['id_tournament = %i', $id]);
        }
        self::$tournaments = [];
        self::destroyWorld();
    }

    protected function setUp(): void {
        parent::setUp();
        $this->world();
        PageWorld::idleArena();
        if (self::$gates === null) {
            self::$gates = GateTypes::create(GateTypes::TOURNAMENT_SCREENS);
            $this->arrangeTournaments();
        }
    }

    public static function screens(): Generator {
        // Screen => queries of a full and of an empty tournament, with the legacy tables and with the unified ones. Of the
        // unified ones ten read the game the gate would show, whole, on a cold cache.
        $expected = [
            'tournament.results'   => [[67, 35], [44, 27]],
            'tournament.games'     => [[63, 34], [34, 26]],
            'tournament.standings' => [[62, 38], [37, 30]],
            'tournament.players'   => [[42, 37], [30, 29]],
        ];
        foreach ($expected as $screen => [$legacy, $unified]) {
            [$full, $empty] = PageGolden::unified() ? $unified : $legacy;
            yield $screen => [$screen, 'full', $full];
            yield $screen . ' of an empty tournament' => [$screen, 'empty', $empty];
        }
    }

    #[Group('golden')]
    #[Test]
    #[DataProvider('screens')]
    public function a_tournament_screen_shows_what_it_showed(string $screen, string $tournament, int $queries): void {
        PageGolden::page('tournament-gate/' . $tournament . '-' . $screen, function () use ($screen, $tournament): array {
            $page = $this->screen($tournament, $screen);

            self::assertSame(200, $page->status, $page->body);
            self::assertSame('gate.' . $screen, $page->headers['X-Screen']);
            return PageText::lines($page->document->body);
        });
    }

    #[Group('golden')]
    #[Test]
    #[DataProvider('screens')]
    public function a_tournament_screen_runs_no_more_queries_than_today(
        string $screen,
        string $tournament,
        int    $queries,
    ): void {
        $page = $this->screen($tournament, $screen);

        self::assertCount($queries, $page->queries, implode("\n", $page->queries));
    }

    #[Test]
    public function the_gate_of_a_tournament_of_an_installation_answers_and_an_unknown_one_is_not_found(): void {
        $id = self::$tournaments['full'] ?? 0;
        $page = PageProbe::get('/tournament/' . $id . '/gate', ajax: true);

        self::assertSame(200, $page->status, $page->body);
        self::assertStringStartsWith('gate.tournament.', $page->headers['X-Screen']);
        self::assertSame(404, PageProbe::get('/tournament/' . $id . '/gate/page-test-nothing', ajax: true)->status);
    }

    private function screen(string $tournament, string $screen): PageProbe {
        return PageProbe::get(
            '/tournament/' . (self::$tournaments[$tournament] ?? 0) . '/gate/' . GateTypes::slug($screen),
            ajax: true,
        );
    }

    private function arrangeTournaments(): void {
        foreach (['full' => 'Page test cup', 'empty' => 'Page test empty cup'] as $key => $name) {
            DB::insert(Tournament::TABLE, [
                'name'   => $name,
                'format' => 'TEAM',
                'start'  => new DateTimeImmutable('2022-09-18 10:00:00'),
            ]);
            self::$tournaments[$key] = DB::getInsertId();
        }
        $tournament = self::$tournaments['full'];

        $teams = [];
        foreach (['Page test red' => 3, 'Page test green' => 1, 'Page test blue' => 0] as $name => $points) {
            DB::insert(Team::TABLE, ['id_tournament' => $tournament, 'name' => $name, 'points' => $points]);
            $teams[] = DB::getInsertId();
        }

        // Two players of each team, linked to the results of the first six players of each imported game.
        $players = [];
        foreach ($teams as $number => $team) {
            foreach ([1, 2] as $member) {
                DB::insert(Player::TABLE, [
                    'id_tournament' => $tournament,
                    'id_team'       => $team,
                    'nickname'      => 'Entrant ' . ($number + 1) . '.' . $member,
                    'captain'       => $member === 1,
                    'sub'           => false,
                ]);
                $players[] = DB::getInsertId();
            }
        }
        foreach (['first', 'second'] as $game) {
            $results = DB::select('evo5_players', '[id_player]')->where('[id_game] = %i', $this->world()->game($game)->id)
                ->orderBy('[vest]')->limit(count($players))->fetchPairs(cache: false);
            foreach (array_values($results) as $index => $id) {
                DB::update('evo5_players', ['id_tournament_player' => $players[$index]], ['[id_player] = %i', $id]);
            }
        }

        // The score and points of the two teams of each game, `null` for the game to come.
        $games = [
            ['10:00', 'first', [[0, 1200, 3], [1, 800, 0]]],
            ['10:30', 'second', [[1, 900, 1], [2, 900, 1]]],
            ['11:00', null, [[0, null, null], [2, null, null]]],
        ];
        foreach ($games as [$time, $played, $sides]) {
            DB::insert(Game::TABLE, [
                'id_tournament' => $tournament,
                'code'          => $played === null ? null : $this->world()->code($played),
                'start'         => new DateTimeImmutable('2022-09-18 ' . $time . ':00'),
            ]);
            $id = DB::getInsertId();
            foreach ($sides as $key => [$team, $score, $points]) {
                DB::insert(GameTeam::TABLE, [
                    'id_game' => $id,
                    'key'     => $key,
                    'id_team' => $teams[$team],
                    'score'   => $score,
                    'points'  => $points,
                ]);
            }
        }
    }
}
