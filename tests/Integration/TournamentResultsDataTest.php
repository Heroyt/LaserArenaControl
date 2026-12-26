<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Competition\Gate\Screens\AbstractTournamentScreen;
use App\Competition\Gate\Screens\TournamentPlayersScreen;
use App\Competition\Gate\Screens\TournamentResultsScreen;
use App\Competition\Models\Game;
use App\Competition\Models\GameTeam;
use App\Competition\Models\Player;
use App\Competition\Models\Team;
use App\Competition\Models\Tournament;
use DateTimeImmutable;
use Lsr\Core\App;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Tests\Support\Pages\GateTypes;

/**
 * What the tournament results read from the database: the aggregates of a team and the players of a tournament.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`.
 * The tournaments this test creates are removed again.
 */
final class TournamentResultsDataTest extends TestCase
{
    /** @var list<int> */
    private array $tournamentIds = [];

    protected function tearDown(): void {
        foreach ($this->tournamentIds as $id) {
            DB::delete(Tournament::TABLE, ['id_tournament = %i', $id]);
        }
    }

    #[Test]
    public function the_score_and_the_results_of_a_team_are_summed_from_its_games_as_integers(): void {
        $tournamentId = $this->createTournament('TEAM');
        DB::insert(Team::TABLE, ['id_tournament' => $tournamentId, 'name' => 'Aggregates']);
        $teamId = DB::getInsertId();
        // The default points of a tournament: 3 for a win, 1 for a draw, 0 for a loss.
        foreach ([[120, 3], [80, 3], [60, 1], [10, 0]] as [$score, $points]) {
            DB::insert(Game::TABLE, ['id_tournament' => $tournamentId, 'start' => new DateTimeImmutable('+1 day')]);
            DB::insert(GameTeam::TABLE, ['id_game' => DB::getInsertId(), 'key' => 0, 'id_team' => $teamId, 'score' => $score, 'points' => $points]);
        }
        ModelRepository::clearInstances();

        $team = Team::get($teamId);

        self::assertSame(270, $team->score);
        self::assertSame(2, $team->wins);
        self::assertSame(1, $team->draws);
        self::assertSame(1, $team->losses);
    }

    #[Test]
    public function the_players_of_a_solo_tournament_are_found_without_teams(): void {
        $tournamentId = $this->createTournament('SOLO');
        $playerIds = [];
        foreach (['Solo A', 'Solo B'] as $nickname) {
            DB::insert(Player::TABLE, ['id_tournament' => $tournamentId, 'nickname' => $nickname]);
            $playerIds[] = DB::getInsertId();
        }
        ModelRepository::clearInstances();

        $screen = (new ReflectionClass(TournamentPlayersScreen::class))->newInstanceWithoutConstructor();
        $screen->setTournament(Tournament::get($tournamentId));
        $method = new ReflectionMethod(AbstractTournamentScreen::class, 'getTournamentPlayerIds');

        $found = $method->invoke($screen, $screen->getTournament());
        sort($found);
        self::assertSame($playerIds, $found);
    }

    /** A worker keeps one screen for every request. */
    #[Test]
    public function a_gate_screen_shows_the_tournament_of_each_request_and_then_the_one_played_latest(): void {
        [$first, $second] = [$this->createTournament('TEAM'), $this->createTournament('TEAM')];
        DB::insert(Game::TABLE, ['id_tournament' => $first, 'start' => new DateTimeImmutable('+10 years')]);
        ModelRepository::clearInstances();

        foreach (GateTypes::TOURNAMENT_SCREENS as $key) {
            $screen = App::getService('gate.' . $key);
            self::assertTrue($screen instanceof TournamentResultsScreen || $screen instanceof AbstractTournamentScreen);

            foreach ([$second, $first] as $asked) {
                $screen->setParams(['tournament' => Tournament::get($asked)]);
                self::assertSame($asked, $screen->getTournament()->id, $key);
            }

            // No tournament asked for: the one with the latest match, also when that changes
            $screen->setParams([]);
            self::assertSame($first, $screen->getTournament()->id, $key);
            DB::insert(Game::TABLE, ['id_tournament' => $second, 'start' => new DateTimeImmutable('+11 years')]);
            $latest = DB::getInsertId();
            ModelRepository::clearInstances();
            self::assertSame($second, $screen->getTournament()->id, $key);
            DB::delete(Game::TABLE, ['[id_game] = %i', $latest]);
            ModelRepository::clearInstances();
        }
    }

    private function createTournament(string $format): int {
        DB::insert(Tournament::TABLE, [
            'name' => 'Results data test',
            'format' => $format,
            'start' => new DateTimeImmutable('+1 day'),
        ]);
        $id = DB::getInsertId();
        $this->tournamentIds[] = $id;
        return $id;
    }
}
