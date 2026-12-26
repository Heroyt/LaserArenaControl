<?php

declare(strict_types=1);

namespace Tests\Integration;

use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\HandEdits\EditsFinishedGames;

/**
 * Characterisation of moving a finished game between groups (`POST /api/games/{code}/group`), before the games move to
 * new tables. Tests named `..._fault` pin behaviour that looks wrong.
 */
final class HandEditGroupTest extends TestCase
{
    use EditsFinishedGames;

    #[Test]
    public function a_game_put_into_a_group_is_marked_unsent_by_the_queue_and_gets_recalculated_skill(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $before = $this->state('game');
        self::assertNull($before['group']);
        $group = $this->newGroup('Hand edit group');
        $this->cachePrint('game');

        self::assertSame(
            [200, ['message' => 'Group set', 'values' => ['game' => $this->world()->code('game'), 'group' => $group]]],
            $this->post('game', 'group', ['groupId' => $group]),
        );

        $between = $this->state('game');
        self::assertSame('Hand edit group', $between['group']);
        self::assertTrue($between['sync']);
        self::assertSame(0, $this->cachedPrints());

        // LaserLiga cannot be reached in the tests: the send fails and the game stays unsent.
        self::assertSame(['RecalculateSkills:true', 'SyncGame:false'], $this->runQueuedTasks());

        $after = $this->state('game');
        self::assertFalse($after['sync']);
        self::assertSame(self::column($before, 'score'), self::column($after, 'score'));
        self::assertSame(self::column($before, 'position'), self::column($after, 'position'));
        self::assertSame($before['teams'], $after['teams']);
        // Saving a game recalculates its skill.
        self::assertSame(
            [1 => -493, 2 => -529, 3 => -569, 4 => -528, 5 => -164, 6 => -374, 7 => 246, 8 => -13, 9 => -897, 10 => 102, 11 => -13],
            self::column($after, 'skill'),
        );
        $this->assertNoEvents();
        $this->assertGolden('evo5-into-group', $after);
    }

    #[Test]
    public function a_game_moves_to_another_group_and_out_of_it_and_the_answer_names_the_group_it_left_fault(): void {
        $this->arrange(['game' => self::TEAM_EVO6]);
        self::assertSame('Skupina 22.11.2026 13:28', $this->state('game')['group']);
        $other = $this->newGroup('Hand edit other group');

        self::assertSame(200, $this->post('game', 'group', ['groupId' => $other])[0]);
        $this->runQueuedTasks();
        $moved = $this->state('game');
        self::assertSame('Hand edit other group', $moved['group']);
        self::assertFalse($moved['sync']);
        $this->markSent('game');

        self::assertSame(
            [200, ['message' => 'Group set', 'values' => ['game' => $this->world()->code('game'), 'group' => $other]]],
            $this->post('game', 'group', ['groupId' => 0]),
        );
        self::assertSame(['RecalculateSkills:true', 'SyncGame:false'], $this->runQueuedTasks());
        $out = $this->state('game');
        self::assertNull($out['group']);
        self::assertFalse($out['sync']);
        $this->assertNoEvents();
        $this->assertGolden('evo6-out-of-group', $out);
    }

    #[Test]
    public function setting_the_same_group_again_changes_nothing_but_marks_the_game_unsent(): void {
        $this->arrange(['game' => self::SOLO_EVO5]);
        $group = $this->newGroup('Hand edit group');
        $this->post('game', 'group', ['groupId' => $group]);
        $this->runQueuedTasks();
        $once = $this->state('game');
        $this->markSent('game');

        self::assertSame(200, $this->post('game', 'group', ['groupId' => $group])[0]);
        self::assertSame(['RecalculateSkills:true', 'SyncGame:false'], $this->runQueuedTasks());

        self::assertSame($once, $this->state('game'));
        self::assertSame(
            1,
            DB::select('evo5_games', 'COUNT(*)')->where('[id_group] = %i', $group)->fetchSingle(false),
        );
    }

    #[Test]
    public function an_unknown_group_is_not_found(): void {
        $this->arrange(['game' => self::TEAM_EVO6]);
        $before = $this->state('game');

        [$status, $answer] = $this->post('game', 'group', ['groupId' => 999999]);

        self::assertSame([404, 'Group not found'], [$status, $answer['title']]);
        self::assertSame([], $this->runQueuedTasks());
        self::assertSame($before, $this->state('game'));
    }

    #[Test]
    public function a_group_id_that_is_no_number_ends_in_an_error_fault(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Id needs to be set before fetching model's data.");
        $this->post('game', 'group', ['groupId' => 'none']);
    }
}
