<?php

declare(strict_types=1);

namespace Tests\Integration;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\HandEdits\EditsFinishedGames;

/**
 * Characterisation of the change of a finished game's mode (`POST /api/games/{code}/changeMode`), before the games move
 * to new tables. Tests named `..._fault` pin behaviour that looks wrong; a change of it must be a decision, not a side
 * effect.
 */
final class HandEditModeChangeTest extends TestCase
{
    use EditsFinishedGames;

    private const array CHANGED = [200, ['message' => 'Game mode changed']];

    #[Test]
    public function a_team_game_made_solo_puts_everybody_into_the_first_team_and_scores_hits_on_team_mates_as_hits(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $before = $this->state('game');
        self::assertSame([1 => 31350, 2 => 6250], self::teamScores($before));
        $this->cachePrint('game');

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]));

        // The scores are recalculated within the request, not in the queue.
        $changed = $this->state('game');
        self::assertSame('SOLO', $changed['gameType']);
        self::assertSame(self::DEATHMATCH, $changed['mode']['id']);
        self::assertSame(array_fill_keys(array_keys($changed['players']), 1), self::column($changed, 'team'));
        self::assertSame([1 => 49100, 2 => 0], self::teamScores($changed));
        self::assertSame(
            [1 => 1000, 2 => 1200, 3 => 17050, 4 => 6650, 5 => 300, 6 => 100, 7 => 1950, 8 => 350, 9 => 3900, 10 => 16350, 11 => 250],
            self::column($changed, 'score'),
        );
        self::assertFalse($changed['sync']);
        self::assertSame(0, $this->cachedPrints());

        self::assertSame(['RecalculateSkills:true'], $this->runQueuedTasks());
        $after = $this->state('game');
        self::assertSame(
            [1 => 386, 2 => 438, 3 => 1091, 4 => 695, 5 => 244, 6 => 221, 7 => 462, 8 => 243, 9 => 562, 10 => 1106, 11 => 265],
            self::column($after, 'skill'),
        );
        $this->assertNoEvents();
        $this->assertGolden('evo5-team-to-solo', ['before' => $before, 'after' => $after]);
    }

    #[Test]
    public function a_team_game_made_solo_keeps_the_positions_of_the_team_scores_fault(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);

        $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]);
        $this->runQueuedTasks();

        $after = $this->state('game');
        // The order of the scores before the change: vest 10 had 14850, vest 3 (now the best, 17050) 14675.
        self::assertSame(
            [1 => 8, 2 => 7, 3 => 2, 4 => 3, 5 => 10, 6 => 11, 7 => 4, 8 => 6, 9 => 5, 10 => 1, 11 => 9],
            self::column($after, 'position'),
        );
        self::assertFalse(self::rankedByScore($after));
    }

    #[Test]
    public function a_team_survival_made_a_solo_survival_keeps_the_bonus_and_ranks_the_emptied_teams_first_fault(): void {
        $this->arrange(['game' => self::SURVIVAL_EVO6]);
        $this->post('game', 'changeMode', ['mode' => self::TEAM_SURVIVAL]);
        $this->runQueuedTasks();
        $team = $this->state('game');
        $this->markSent('game');

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => self::SURVIVAL]));
        self::assertSame(['RecalculateSkills:true'], $this->runQueuedTasks());

        $solo = $this->state('game');
        self::assertSame('SOLO', $solo['gameType']);
        // Vest 3 did not survive; nobody gets the bonus twice.
        self::assertSame(
            [1 => 1000, 2 => 1000, 3 => 0, 4 => 1000, 6 => 1000, 7 => 1000, 8 => 1000, 9 => 1000],
            self::column($solo, 'scoreBonus'),
        );
        self::assertSame([1 => 12250, 3 => 0, 4 => 0, 5 => 0], self::teamScores($solo));
        self::assertSame(
            [1 => 4, 3 => 1, 4 => 2, 5 => 3],
            array_map(static fn (array $row) => $row['position'], $solo['teams']),
        );
        self::assertFalse(self::rankedByScore($solo));
        $this->assertNoEvents();
        $this->assertGolden('evo6-team-survival-to-solo', ['team' => $team, 'solo' => $solo]);
    }

    #[Test]
    public function a_tma_made_barvicky_becomes_solo_as_the_seeded_barvicky_is(): void {
        $this->arrange(['game' => self::TMA_EVO6]);

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => self::BARVICKY]));
        self::assertSame(['RecalculateSkills:true'], $this->runQueuedTasks());

        $after = $this->state('game');
        self::assertSame('SOLO', $after['gameType']);
        self::assertSame(self::BARVICKY, $after['mode']['id']);
        self::assertSame(array_fill_keys(array_keys($after['players']), 0), self::column($after, 'team'));
        self::assertSame([0 => 22050, 1 => 0, 2 => 0, 3 => 0, 4 => 0], self::teamScores($after));
        $this->assertGolden('evo6-tma-to-barvicky', $after);
    }

    /** @return Generator<string, array{string}> */
    public static function soloGames(): Generator {
        yield 'EVO-5' => [self::SOLO_EVO5];
        yield 'EVO-6' => [self::SOLO_EVO6];
    }

    #[Test]
    #[DataProvider('soloGames')]
    public function a_solo_game_is_not_made_a_team_game_but_the_answer_says_the_mode_changed_fault(string $fixture): void {
        $this->arrange(['game' => $fixture]);
        $before = $this->state('game');
        $this->cachePrint('game');

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => self::TEAM_DEATHMATCH]));

        self::assertSame([], $this->runQueuedTasks());
        self::assertSame($before, $this->state('game'));
        self::assertSame(2, $this->cachedPrints());
        $this->assertNoEvents();
    }

    #[Test]
    public function between_team_modes_the_scores_the_unsent_mark_and_the_print_cache_wait_for_the_queue_fault(): void {
        $this->arrange(['game' => self::BASES_EVO5]);
        $before = $this->state('game');
        $this->cachePrint('game');

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => self::TMA]));

        // Until a jobs worker runs: the new mode with the old scores, still marked as sent to LaserLiga, and the
        // results printed before the change are still the cached ones.
        $between = $this->state('game');
        self::assertSame(self::TMA, $between['mode']['id']);
        self::assertSame('3-TEAM-Zakladny', $between['modeName']);
        self::assertSame(self::column($before, 'score'), self::column($between, 'score'));
        self::assertTrue($between['sync']);
        self::assertSame(2, $this->cachedPrints());

        self::assertSame(['RecalculateScores:true', 'RecalculateSkills:true'], $this->runQueuedTasks());

        $after = $this->state('game');
        self::assertFalse($after['sync']);
        self::assertSame(0, $this->cachedPrints());
        self::assertSame([1 => 3100, 2 => 775], self::teamScores($after));
        self::assertSame(
            [1 => 300, 2 => 1200, 3 => -650, 7 => 1300, 8 => 600, 9 => -550, 11 => 1675],
            self::column($after, 'score'),
        );
        self::assertSame(self::column($before, 'team'), self::column($after, 'team'));
        $this->assertNoEvents();
        $this->assertGolden('evo5-bases-to-tma', ['before' => $before, 'after' => $after]);
    }

    #[Test]
    public function between_team_modes_the_queued_recalculation_keeps_the_old_positions_fault(): void {
        $this->addMode(9101, 'Hand edit custom', 'evo5,evo6');
        $this->arrange(['game' => self::TEAM_EVO5]);
        $before = $this->state('game');

        // A mode that scores team mates as enemies, so that the new scores rank the players differently
        $this->post('game', 'changeMode', ['mode' => 9101]);
        $this->runQueuedTasks();

        $after = $this->state('game');
        self::assertSame(
            [1 => 700, 2 => 300, 3 => 15750, 4 => 6650, 5 => 300, 6 => 0, 7 => 1650, 8 => 350, 9 => 3300, 10 => 14950, 11 => 250],
            self::column($after, 'score'),
        );
        self::assertSame(self::column($before, 'position'), self::column($after, 'position'));
        self::assertFalse(self::rankedByScore($after));
    }

    /** @return Generator<string, array{string, string, array<int, int>, array<int, int>}> */
    public static function teamSurvival(): Generator {
        yield 'EVO-5' => ['evo5', self::TEAM_EVO5, [1 => 35350, 2 => 13250], [1 => 31350, 2 => 6250]];
        yield 'EVO-6' => ['evo6', self::TEAM_EVO6, [0 => 19600, 1 => 2450], [0 => 15600, 1 => -1550]];
    }

    /**
     * @param array<int, int> $survival
     * @param array<int, int> $deathmatch
     */
    #[Test]
    #[DataProvider('teamSurvival')]
    public function team_survival_gives_survivors_its_bonus_and_the_next_mode_takes_it_back(
        string $system,
        string $fixture,
        array  $survival,
        array  $deathmatch,
    ): void {
        $this->arrange(['game' => $fixture]);

        $this->post('game', 'changeMode', ['mode' => self::TEAM_SURVIVAL]);
        self::assertSame(['RecalculateScores:true', 'RecalculateSkills:true'], $this->runQueuedTasks());
        $bonus = $this->state('game');
        self::assertSame(array_fill_keys(array_keys($bonus['players']), 1000), self::column($bonus, 'scoreBonus'));
        self::assertSame($survival, self::teamScores($bonus));

        $this->post('game', 'changeMode', ['mode' => self::TEAM_DEATHMATCH]);
        // The bonus is gone from the players at once, their scores still hold it until the queue runs.
        $between = $this->state('game');
        self::assertSame(array_fill_keys(array_keys($between['players']), 0), self::column($between, 'scoreBonus'));
        self::assertSame($survival, self::teamScores($between));
        $this->runQueuedTasks();

        $after = $this->state('game');
        self::assertSame($deathmatch, self::teamScores($after));
        self::assertFalse($after['sync']);
        $this->assertNoEvents();
        $this->assertGolden($system . '-team-survival-and-back', ['survival' => $bonus, 'deathmatch' => $after]);
    }

    /** @return Generator<string, array{string, string, array<int, int>, array<int, int>}> */
    public static function customModes(): Generator {
        yield 'EVO-5' => [
            'evo5',
            self::TEAM_EVO5,
            [1 => 33050, 2 => 11150],
            [1 => 700, 2 => 300, 3 => 15750, 4 => 6650, 5 => 300, 6 => 0, 7 => 1650, 8 => 350, 9 => 3300, 10 => 14950, 11 => 250],
        ];
        yield 'EVO-6' => [
            'evo6',
            self::TEAM_EVO6,
            [0 => 18750, 1 => -850],
            [1 => 2050, 2 => 1850, 3 => -350, 6 => 200, 7 => 3800, 13 => 8900, 14 => -2550, 15 => 4000],
        ];
    }

    /**
     * @param array<int, int> $teams
     * @param array<int, int> $players
     */
    #[Test]
    #[DataProvider('customModes')]
    public function a_mode_without_code_of_its_own_scores_team_mates_as_enemies_and_drops_powers_fault(
        string $system,
        string $fixture,
        array  $teams,
        array  $players,
    ): void {
        $this->addMode(9101, 'Hand edit custom', 'evo5,evo6');
        $this->arrange(['game' => $fixture]);

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => 9101]));
        self::assertSame(['RecalculateScores:true', 'RecalculateSkills:true'], $this->runQueuedTasks());

        $after = $this->state('game');
        self::assertSame(['id' => 9101, 'name' => 'Hand edit custom', 'type' => 'TEAM'], $after['mode']);
        self::assertSame($players, self::column($after, 'score'));
        self::assertSame($teams, self::teamScores($after));
        $this->assertGolden($system . '-custom-mode', $after);
    }

    /** @return Generator<string, array{string, string, array<int, int>}> */
    public static function soloSurvival(): Generator {
        yield 'EVO-5' => [
            'evo5',
            self::SOLO_EVO5,
            [1 => 7650, 2 => 4600, 3 => 7000, 4 => 2000, 5 => 6000, 6 => -200, 7 => -3700, 8 => 8800, 9 => 10350],
        ];
        yield 'EVO-6' => ['evo6', self::SOLO_EVO6, [1 => 3700, 2 => 1850, 3 => 6350, 4 => 1850, 5 => 2600]];
    }

    /** @param array<int, int> $scores */
    #[Test]
    #[DataProvider('soloSurvival')]
    public function a_solo_game_made_a_survival_gets_the_survival_bonus(string $system, string $fixture, array $scores): void {
        $this->arrange(['game' => $fixture]);
        $before = $this->state('game');

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => self::SURVIVAL]));
        self::assertSame(['RecalculateScores:true', 'RecalculateSkills:true'], $this->runQueuedTasks());

        $after = $this->state('game');
        self::assertSame(array_fill_keys(array_keys($after['players']), 1000), self::column($after, 'scoreBonus'));
        self::assertSame($scores, self::column($after, 'score'));
        self::assertFalse($after['sync']);
        $this->assertGolden($system . '-solo-to-survival', ['before' => $before, 'after' => $after]);
    }

    #[Test]
    public function a_survival_made_a_deathmatch_loses_the_bonus(): void {
        $this->arrange(['game' => self::SURVIVAL_EVO5]);
        $before = $this->state('game');
        self::assertSame(
            [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 1000, 7 => 0, 9 => 0, 10 => 0, 11 => 1000],
            self::column($before, 'scoreBonus'),
        );

        $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]);
        $this->runQueuedTasks();

        $after = $this->state('game');
        self::assertSame(array_fill_keys(array_keys($after['players']), 0), self::column($after, 'scoreBonus'));
        self::assertSame(
            [1 => 1300, 2 => 1800, 3 => 800, 4 => 2000, 5 => 4550, 7 => 200, 9 => 1200, 10 => 1000, 11 => 350],
            self::column($after, 'score'),
        );
        self::assertSame([5 => 13200], self::teamScores($after));
        $this->assertGolden('evo5-survival-to-deathmatch', ['before' => $before, 'after' => $after]);
    }
}
