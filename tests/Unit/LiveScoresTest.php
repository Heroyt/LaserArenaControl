<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\Live\LiveRules;
use App\Agent\Live\LiveScores;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Agent\FixedLiveRules;

/**
 * The live score from the hits of the feed and the rules of the game.
 */
final class LiveScoresTest extends TestCase
{
    /**
     * @return iterable<string, array{array<int, array<int, int>>, array<int, int>, array<int, int>}>
     */
    public static function hits(): iterable {
        yield 'hitting an opponent, and being hit by one' => [[1 => [3 => 2]], [1 => 200, 2 => 0, 3 => -100, 4 => 0], [0 => 200, 1 => -100]];
        yield 'hitting a teammate, and being hit by one' => [[1 => [2 => 2]], [1 => -150, 2 => -50, 3 => 0, 4 => 0], [0 => -200, 1 => 0]];
        yield 'both ways at once' => [
            [1 => [3 => 3, 2 => 1], 3 => [1 => 1]],
            [1 => 175, 2 => -25, 3 => -50, 4 => 0],
            [0 => 150, 1 => -50],
        ];
        yield 'nobody hit anybody' => [[], [1 => 0, 2 => 0, 3 => 0, 4 => 0], [0 => 0, 1 => 0]];
    }

    /**
     * @param array<int, array<int, int>> $matrix
     * @param array<int, int> $players
     * @param array<int, int> $teams
     */
    #[Test]
    #[DataProvider('hits')]
    public function each_hit_counts_by_the_rules_of_the_game(array $matrix, array $players, array $teams): void {
        self::assertSame(['players' => $players, 'teams' => $teams], LiveScores::scores(FixedLiveRules::teams(), $matrix));
    }

    #[Test]
    public function in_a_solo_game_everybody_is_an_opponent(): void {
        $rules = FixedLiveRules::teams(solo: true);

        self::assertSame(
            ['players' => [1 => 200, 2 => -100, 3 => 0, 4 => 0], 'teams' => []],
            LiveScores::scores($rules, [1 => [2 => 2]]),
        );
        self::assertSame(0, LiveScores::counts([1 => [2 => 2]], $rules)[1]['hitsOwn']);
    }

    #[Test]
    public function a_game_whose_points_the_feed_cannot_follow_has_no_score(): void {
        $rules = FixedLiveRules::teams(unsupported: LiveRules::UNSUPPORTED_SHOTS);

        self::assertNull(LiveScores::scores($rules, [1 => [3 => 1]]));
    }

    #[Test]
    public function a_vest_the_game_does_not_have_leaves_it_without_a_score(): void {
        self::assertNull(LiveScores::scores(FixedLiveRules::teams(), [1 => [9 => 1]]));
    }
}
