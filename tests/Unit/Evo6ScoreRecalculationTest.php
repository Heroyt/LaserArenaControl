<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\GameModels\Game\Lasermaxx\Evo6\Game;
use App\GameModels\Game\Lasermaxx\Evo6\GameModes\SensorTag;
use Generator;
use Lsr\Lg\Results\Enums\GameModeType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Golden\GoldenFixtures;
use Tests\Support\Golden\GoldenGameModes;
use Tests\Support\Golden\ParserFactory;

/**
 * What the EVO-6 score recalculation guarantees: the score the console reports (every component) plus the bonus of the
 * game mode, a team that scores what its players score, and a bonus that is never added twice.
 */
final class Evo6ScoreRecalculationTest extends TestCase
{
    private const string SURVIVAL = 'evo6-0602022-pisek-0427-04-s-survival-bm.game';
    private const string TEAM_SURVIVAL = 'evo6-0602022-fs-0115-04-t-survival-bm.game';

    protected function setUp(): void {
        parent::setUp();
        GoldenFixtures::useApplicationContainer();
    }

    /**
     * @return Generator<string, array{string}>
     */
    public static function evo6Fixtures(): Generator {
        foreach (GoldenFixtures::games() as $path) {
            if (str_starts_with(basename($path), 'evo6-')) {
                yield basename($path) => [basename($path)];
            }
        }
    }

    #[DataProvider('evo6Fixtures')]
    public function test_team_score_is_the_sum_of_its_players_after_import_and_recalculation(string $fixture): void {
        $game = $this->import($fixture);
        if ( ! $game->isFinished()) {
            $this->markTestSkipped('Unfinished game has no scores.');
        }

        $this->assertTeamsScoreTheirPlayers($game, 'import');

        $game->recalculateScores();
        $this->assertTeamsScoreTheirPlayers($game, 'recalculation');
    }

    #[DataProvider('evo6Fixtures')]
    public function test_recalculation_of_an_imported_game_is_idempotent(string $fixture): void {
        $game = $this->import($fixture);
        if ( ! $game->isFinished()) {
            $this->markTestSkipped('Unfinished game has no scores.');
        }

        $game->recalculateScores();
        $once = $this->scores($game);
        $game->recalculateScores();

        $this->assertSame($once, $this->scores($game));
    }

    /**
     * @return Generator<string, array{string}>
     */
    public static function survivalFixtures(): Generator {
        yield 'solo survival' => [self::SURVIVAL];
        yield 'team survival' => [self::TEAM_SURVIVAL];
    }

    #[DataProvider('survivalFixtures')]
    public function test_recalculation_keeps_the_survival_bonus_without_adding_it_twice(string $fixture): void {
        $game = $this->import($fixture);
        $imported = $this->scores($game);
        $bonus = array_sum(array_map(static fn ($player) => $player->scoreBonus, $game->players->getAll()));
        $this->assertGreaterThan(0, $bonus, 'The fixture has surviving players.');

        $game->recalculateScores();
        $game->recalculateScores();

        $this->assertSame($imported, $this->scores($game));
        $this->assertSame(
            $bonus,
            array_sum(array_map(static fn ($player) => $player->scoreBonus, $game->players->getAll())),
        );
    }

    public function test_recalculation_after_a_change_to_a_mode_without_bonus_drops_the_bonus(): void {
        $game = $this->import(self::SURVIVAL);
        $withBonus = array_sum(array_map(static fn ($player) => $player->score, $game->players->getAll()));
        $bonus = array_sum(array_map(static fn ($player) => $player->scoreBonus, $game->players->getAll()));
        $this->assertGreaterThan(0, $bonus);

        $game->mode = new GoldenGameModes()->find('01-S-DM', GameModeType::SOLO, 'evo6');
        $game->recalculateScores();

        $this->assertSame(
            $withBonus - $bonus,
            array_sum(array_map(static fn ($player) => $player->score, $game->players->getAll())),
        );
        $this->assertSame(
            0,
            array_sum(array_map(static fn ($player) => $player->scoreBonus, $game->players->getAll())),
        );
    }

    public function test_recalculation_after_a_change_to_survival_awards_the_bonus_once(): void {
        $game = $this->import('evo6-0602022-fs-0174-02-s-dm-bm.game');
        $before = array_sum(array_map(static fn ($player) => $player->score, $game->players->getAll()));
        $this->assertSame(0, array_sum(array_map(static fn ($player) => $player->scoreBonus, $game->players->getAll())));

        $game->mode = new GoldenGameModes()->find('04-S-SURVIVAL-BM', GameModeType::SOLO, 'evo6');
        $game->recalculateScores();
        $game->recalculateScores();

        $bonus = array_sum(array_map(static fn ($player) => $player->scoreBonus, $game->players->getAll()));
        $this->assertGreaterThan(0, $bonus);
        $this->assertSame(0, $bonus % 1000);
        $this->assertSame(
            $before + $bonus,
            array_sum(array_map(static fn ($player) => $player->score, $game->players->getAll())),
        );
        $this->assertTeamsScoreTheirPlayers($game, 'the change of the mode');
    }

    public function test_recalculating_a_survival_game_keeps_the_imported_ammo(): void {
        $game = $this->import(self::SURVIVAL);
        $ammo = [];
        foreach ($game->players->getAll() as $player) {
            $player->ammoRest = 7 + $player->vest; // what the database holds
            $ammo[$player->vest] = $player->ammoRest;
        }

        $game->recalculateScores();

        $restAfter = [];
        foreach ($game->players->getAll() as $player) {
            $restAfter[$player->vest] = $player->ammoRest;
        }
        $this->assertSame($ammo, $restAfter);
    }

    public function test_recalculation_after_a_change_to_survival_keeps_the_console_ammo(): void {
        $game = $this->import('evo6-0602022-fs-0174-02-s-dm-bm.game');
        $ammo = [];
        foreach ($game->players->getAll() as $player) {
            $ammo[$player->vest] = $player->ammoRest;
        }

        $game->mode = new GoldenGameModes()->find('04-S-SURVIVAL-BM', GameModeType::SOLO, 'evo6');
        $game->recalculateScores();

        $restAfter = [];
        foreach ($game->players->getAll() as $player) {
            $restAfter[$player->vest] = $player->ammoRest;
        }
        $this->assertSame($ammo, $restAfter);
    }

    public function test_survival_then_another_mode_then_survival_earns_the_bonus_back(): void {
        $game = $this->import(self::SURVIVAL);
        $imported = $this->scores($game);

        $game->mode = new GoldenGameModes()->find('01-S-DM', GameModeType::SOLO, 'evo6');
        $game->dropScoreBonus();
        $game->recalculateScores();
        $this->assertSame(
            0,
            array_sum(array_map(static fn ($player) => $player->scoreBonus, $game->players->getAll())),
        );

        $game->mode = new GoldenGameModes()->find('04-S-SURVIVAL-BM', GameModeType::SOLO, 'evo6');
        $game->dropScoreBonus();
        $game->recalculateScores();
        $game->recalculateScores();

        $this->assertSame($imported, $this->scores($game));
    }

    public function test_a_switch_between_survival_and_sensor_tag_awards_the_bonus_of_the_new_mode(): void {
        $game = $this->import(self::TEAM_SURVIVAL);
        $imported = $this->scores($game);
        $alive = 0;
        $survivors = 0;
        foreach ($game->players->getAll() as $player) {
            $alive += $player->getRemainingLives() > 0 ? 1 : 0;
            $survivors += $player->scoreBonus > 0 ? 1 : 0;
        }
        $this->assertGreaterThan($survivors, $alive, 'The fixture has a player with lives but without ammo.');

        $sensorTag = new SensorTag();
        $sensorTag->type = GameModeType::TEAM;
        $game->mode = $sensorTag;
        $game->dropScoreBonus();
        $game->recalculateScores();

        $this->assertSame(
            $alive * 1000,
            array_sum(array_map(static fn ($player) => $player->scoreBonus, $game->players->getAll())),
        );
        $this->assertTeamsScoreTheirPlayers($game, 'the switch to Sensor Tag');

        $game->mode = new GoldenGameModes()->find('04-T-SURVIVAL-BM', GameModeType::TEAM, 'evo6');
        $game->dropScoreBonus();
        $game->recalculateScores();

        $this->assertSame($imported, $this->scores($game));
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

    /**
     * Import a fixture and let the teams know their players, as a game loaded from the database does.
     */
    private function import(string $fixture): Game {
        $contents = file_get_contents(GoldenFixtures::dir() . $fixture);
        $this->assertIsString($contents);

        $parser = ParserFactory::create('evo6', new GoldenGameModes());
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
