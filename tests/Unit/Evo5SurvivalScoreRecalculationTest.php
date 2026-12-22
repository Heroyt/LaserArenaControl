<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\GameModels\Game\Lasermaxx\Evo5\Game;
use Generator;
use Lsr\Lg\Results\Enums\GameModeType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Golden\GoldenFixtures;
use Tests\Support\Golden\GoldenGameModes;
use Tests\Support\Golden\ParserFactory;

/**
 * What the EVO-5 Survival score recalculation guarantees (the rule of the EVO-6 recalculation): the survival bonus is
 * part of the imported score and of the team score, a recalculation keeps it without adding it twice, and a game
 * switched to another game mode and back earns it again from the saved data of the game.
 */
final class Evo5SurvivalScoreRecalculationTest extends TestCase
{
    protected function setUp(): void {
        parent::setUp();
        GoldenFixtures::useApplicationContainer();
    }

    /**
     * @return Generator<string, array{string}>
     */
    public static function survivalFixtures(): Generator {
        yield 'survival' => ['evo5-0504013-0954_archive-3-solo-survival.game'];
        yield 'survival with limited ammo' => ['evo5-0504014-0022_archive-3-solo-survivalbm.game'];
    }

    #[DataProvider('survivalFixtures')]
    public function test_team_score_is_the_sum_of_its_players_after_import_and_recalculation(string $fixture): void {
        $game = $this->import($fixture);
        $this->assertGreaterThan(0, $this->bonus($game), 'The fixture has surviving players.');

        $this->assertTeamsScoreTheirPlayers($game, 'import');

        $game->recalculateScores();
        $this->assertTeamsScoreTheirPlayers($game, 'recalculation');
    }

    #[DataProvider('survivalFixtures')]
    public function test_recalculation_keeps_the_survival_bonus_without_adding_it_twice(string $fixture): void {
        $game = $this->import($fixture);
        $imported = $this->scores($game);
        $bonus = $this->bonus($game);

        $game->recalculateScores();
        $game->recalculateScores();

        $this->assertSame($imported, $this->scores($game));
        $this->assertSame($bonus, $this->bonus($game));
    }

    #[DataProvider('survivalFixtures')]
    public function test_a_change_to_a_mode_without_bonus_drops_the_bonus(string $fixture): void {
        $game = $this->import($fixture);
        $withBonus = array_sum($this->scores($game)['players']);
        $bonus = $this->bonus($game);

        $game->mode = new GoldenGameModes()->find('3-SOLO-DM', GameModeType::SOLO, 'evo5');
        $game->dropScoreBonus();
        $game->recalculateScores();

        $this->assertSame($withBonus - $bonus, array_sum($this->scores($game)['players']));
        $this->assertSame(0, $this->bonus($game));
        $this->assertTeamsScoreTheirPlayers($game, 'the change of the mode');
    }

    #[DataProvider('survivalFixtures')]
    public function test_survival_then_another_mode_then_survival_earns_the_bonus_back(string $fixture): void {
        $game = $this->import($fixture);
        $imported = $this->scores($game);

        $game->mode = new GoldenGameModes()->find('3-SOLO-DM', GameModeType::SOLO, 'evo5');
        $game->dropScoreBonus();
        $game->recalculateScores();

        // What the database holds for a game imported in another mode: the console's ammo, not what Survival computes.
        foreach ($game->players->getAll() as $player) {
            $player->ammoRest = 0;
        }

        $game->mode = new GoldenGameModes()->find('3-SOLO-SURVIVAL', GameModeType::SOLO, 'evo5');
        $game->dropScoreBonus();
        $game->recalculateScores();
        $game->recalculateScores();

        $this->assertSame($imported, $this->scores($game));
    }

    /**
     * @return array{players:array<int,int>,teams:array<int,int>}
     */
    private function scores(Game $game): array {
        $players = [];
        foreach ($game->players->getAll() as $player) {
            $players[$player->vest] = $player->score;
        }
        $teams = [];
        foreach ($game->teams->getAll() as $team) {
            $teams[$team->color] = $team->score;
        }
        return ['players' => $players, 'teams' => $teams];
    }

    private function bonus(Game $game): int {
        return array_sum(array_map(static fn ($player) => $player->scoreBonus, $game->players->getAll()));
    }

    private function assertTeamsScoreTheirPlayers(Game $game, string $when): void {
        foreach ($game->teams->getAll() as $team) {
            $sum = 0;
            foreach ($game->players->getAll() as $player) {
                if ($player->team === $team) {
                    $sum += $player->score;
                }
            }
            $this->assertSame($sum, $team->score, 'Team ' . $team->color . ' after ' . $when);
        }
    }

    /**
     * Import a fixture and let the teams know their players, as a game loaded from the database does.
     */
    private function import(string $fixture): Game {
        $contents = file_get_contents(GoldenFixtures::dir() . $fixture);
        $this->assertIsString($contents);

        $parser = ParserFactory::create('evo5', new GoldenGameModes());
        $parser->setSource($fixture, $contents, 1_700_000_000);
        $game = $parser->parse();
        $this->assertInstanceOf(Game::class, $game);
        // The harness' player class only differs in not reading hits from the database.
        $game->playerClass = get_parent_class($game->playerClass) ?: $game->playerClass;
        $id = 0;
        foreach ($game->teams->getAll() as $team) {
            $team->id = ++$id;
        }
        $id = 0;
        foreach ($game->players->getAll() as $player) {
            $player->id = ++$id;
        }
        foreach ($game->players->getAll() as $player) {
            $player->team?->players->add($player);
        }
        return $game;
    }
}
