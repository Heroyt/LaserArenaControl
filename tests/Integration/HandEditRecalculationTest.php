<?php

declare(strict_types=1);

namespace Tests\Integration;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\HandEdits\EditsFinishedGames;

/**
 * Characterisation of the recalculation of a finished game's scores (`POST /api/games/{code}/recalcScores`) and skill
 * (`POST /api/games/{code}/recalcSkill`), before the games move to new tables. Tests named `..._fault` pin behaviour
 * that looks wrong.
 */
final class HandEditRecalculationTest extends TestCase
{
    use EditsFinishedGames;

    private const array SCORES = [200, ['message' => 'Scores recalculated']];
    private const array SKILLS = [200, ['message' => 'Skills recalculated']];

    #[Test]
    public function recalculating_an_untouched_evo6_team_game_lowers_scores_as_deaths_by_team_mates_count_like_hits_on_them_fault(): void {
        $this->arrange(['game' => self::TEAM_EVO6]);
        $before = $this->state('game');
        self::assertSame([0 => 15600, 1 => -1550], self::teamScores($before));
        $this->cachePrint('game');

        self::assertSame(self::SCORES, $this->post('game', 'recalcScores'));

        self::assertSame([], $this->runQueuedTasks());
        $after = $this->state('game');
        self::assertSame(
            [1 => 1750, 2 => 1825, 3 => -700, 6 => 0, 7 => 3150, 13 => 7075, 14 => -2775, 15 => 3175],
            self::column($after, 'score'),
        );
        self::assertSame([0 => 15150, 1 => -1650], self::teamScores($after));
        self::assertFalse($after['sync']);
        self::assertSame(0, $this->cachedPrints());
        $this->assertNoEvents();
        $this->assertGolden('evo6-recalculate-scores', ['before' => $before, 'after' => $after]);
    }

    #[Test]
    public function recalculating_an_untouched_evo5_game_changes_the_scores_of_powers_and_team_mates_fault(): void {
        $this->arrange(['game' => self::BASES_EVO5]);
        $before = $this->state('game');
        self::assertSame([1 => 0, 2 => 100, 3 => 0, 7 => 100, 8 => 100, 9 => 0, 11 => 0], self::column($before, 'scorePowers'));

        self::assertSame(self::SCORES, $this->post('game', 'recalcScores'));

        $after = $this->state('game');
        self::assertSame([1 => 0, 2 => 200, 3 => 0, 7 => 200, 8 => 200, 9 => 0, 11 => 0], self::column($after, 'scorePowers'));
        self::assertSame(
            [1 => 325, 2 => 1225, 3 => -650, 7 => 1325, 8 => 600, 9 => -550, 11 => 1675],
            self::column($after, 'score'),
        );
        self::assertSame([1 => 3150, 2 => 800], self::teamScores($after));
        self::assertFalse($after['sync']);
        $this->assertGolden('evo5-recalculate-scores', ['before' => $before, 'after' => $after]);
    }

    /** @return Generator<string, array{string}> */
    public static function survival(): Generator {
        yield 'EVO-5 with the bonus of the import' => [self::SURVIVAL_EVO5];
        yield 'EVO-6' => [self::SOLO_EVO6];
    }

    #[Test]
    #[DataProvider('survival')]
    public function recalculating_twice_gives_the_same_game_and_never_a_second_bonus(string $fixture): void {
        $this->arrange(['game' => $fixture]);
        $this->post('game', 'changeMode', ['mode' => self::SURVIVAL]);
        $this->runQueuedTasks();
        $once = $this->state('game');
        $bonus = array_sum(self::column($once, 'scoreBonus'));
        self::assertGreaterThan(0, $bonus);

        self::assertSame(self::SCORES, $this->post('game', 'recalcScores'));
        self::assertSame(self::SCORES, $this->post('game', 'recalcScores'));

        $twice = $this->state('game');
        self::assertSame(self::column($once, 'score'), self::column($twice, 'score'));
        self::assertSame($bonus, array_sum(self::column($twice, 'scoreBonus')));
        $this->assertNoEvents();
    }

    #[Test]
    public function recalculating_an_evo6_solo_game_keeps_its_scores_swaps_two_equal_ones_and_marks_it_unsent(): void {
        $this->arrange(['game' => self::SOLO_EVO6]);
        $before = $this->state('game');

        self::assertSame(self::SCORES, $this->post('game', 'recalcScores'));

        $after = $this->state('game');
        self::assertSame(self::column($before, 'score'), self::column($after, 'score'));
        // Vests 2 and 4 have the same score and change places.
        self::assertSame([1 => 2, 2 => 5, 3 => 1, 4 => 4, 5 => 3], self::column($before, 'position'));
        self::assertSame([1 => 2, 2 => 4, 3 => 1, 4 => 5, 5 => 3], self::column($after, 'position'));
        self::assertTrue($before['sync']);
        self::assertFalse($after['sync']);
    }

    /** @return Generator<string, array{int, array<int, int>}> */
    public static function changedModes(): Generator {
        yield 'made solo' => [
            self::DEATHMATCH,
            [1 => 7, 2 => 6, 3 => 1, 4 => 3, 5 => 9, 6 => 11, 7 => 5, 8 => 8, 9 => 4, 10 => 2, 11 => 10],
        ];
        yield 'between team modes' => [
            self::TMA,
            [1 => 6, 2 => 8, 3 => 2, 4 => 3, 5 => 10, 6 => 11, 7 => 4, 8 => 7, 9 => 5, 10 => 1, 11 => 9],
        ];
    }

    /** @param array<int, int> $positions */
    #[Test]
    #[DataProvider('changedModes')]
    public function a_recalculation_after_a_mode_change_ranks_the_players_by_the_new_scores(int $mode, array $positions): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->post('game', 'changeMode', ['mode' => $mode]);
        $this->runQueuedTasks();

        self::assertSame(self::SCORES, $this->post('game', 'recalcScores'));

        $after = $this->state('game');
        self::assertSame($positions, self::column($after, 'position'));
        self::assertTrue(self::rankedByScore($after));
    }

    /** @return Generator<string, array{string, string, array<int, int>, array<int, int>}> */
    public static function skills(): Generator {
        yield 'EVO-5 team' => [
            'evo5-team',
            self::TEAM_EVO5,
            [1 => -373, 2 => -421, 3 => -510, 4 => -467, 5 => -9, 6 => -202, 7 => 280, 8 => 68, 9 => -691, 10 => 101, 11 => 114],
            [1 => -493, 2 => -529, 3 => -569, 4 => -528, 5 => -164, 6 => -374, 7 => 246, 8 => -13, 9 => -897, 10 => 102, 11 => -13],
        ];
        yield 'EVO-5 solo' => [
            'evo5-solo',
            self::SOLO_EVO5,
            [1 => 748, 2 => 630, 3 => 706, 4 => 474, 5 => 692, 6 => 373, 7 => 108, 8 => 791, 9 => 990],
            [1 => 693, 2 => 522, 3 => 634, 4 => 341, 5 => 602, 6 => 212, 7 => -70, 8 => 750, 9 => 946],
        ];
        yield 'EVO-6 team' => [
            'evo6-team',
            self::TEAM_EVO6,
            [1 => 247, 2 => 262, 3 => -32, 6 => 173, 7 => 173, 13 => -117, 14 => 12, 15 => 125],
            [1 => 54, 2 => 42, 3 => -128, 6 => 56, 7 => 85, 13 => -102, 14 => -114, 15 => 76],
        ];
        yield 'EVO-6 solo' => [
            'evo6-solo',
            self::SOLO_EVO6,
            [1 => 558, 2 => 423, 3 => 756, 4 => 447, 5 => 477],
            [1 => 511, 2 => 304, 3 => 716, 4 => 290, 5 => 397],
        ];
    }

    /**
     * The import counts every player's position part of the skill as a winner's; the recalculation counts the real
     * positions.
     *
     * @param array<int, int> $imported
     * @param array<int, int> $recalculated
     */
    #[Test]
    #[DataProvider('skills')]
    public function recalculating_the_skill_of_an_untouched_game_gives_other_values_than_the_import_fault(
        string $name,
        string $fixture,
        array  $imported,
        array  $recalculated,
    ): void {
        $this->arrange(['game' => $fixture]);
        $before = $this->state('game');
        self::assertSame($imported, self::column($before, 'skill'));
        $this->cachePrint('game');

        self::assertSame(self::SKILLS, $this->post('game', 'recalcSkill'));

        self::assertSame([], $this->runQueuedTasks());
        $after = $this->state('game');
        self::assertSame($recalculated, self::column($after, 'skill'));
        // Nothing but the skill changes.
        self::assertSame(self::column($before, 'score'), self::column($after, 'score'));
        self::assertSame(self::column($before, 'position'), self::column($after, 'position'));
        self::assertSame($before['teams'], $after['teams']);
        self::assertSame(0, $this->cachedPrints());
        $this->assertNoEvents();
        $this->assertGolden($name . '-recalculate-skill', $after);
    }

    #[Test]
    public function a_game_with_recalculated_skill_stays_marked_as_sent_fault(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $before = $this->state('game');

        $this->post('game', 'recalcSkill');

        $after = $this->state('game');
        self::assertNotSame(self::column($before, 'skill'), self::column($after, 'skill'));
        self::assertTrue($after['sync']);
    }
}
