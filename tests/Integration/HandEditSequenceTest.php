<?php

declare(strict_types=1);

namespace Tests\Integration;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\HandEdits\EditsFinishedGames;
use Tests\Support\InProcessClient;

/**
 * Characterisation of hand edits that follow each other on one finished game, before the games move to new tables.
 */
final class HandEditSequenceTest extends TestCase
{
    use EditsFinishedGames;

    /** A folder with a copy of the game's result file, for the import from the games list */
    private ?string $results = null;

    #[Test]
    public function a_change_to_solo_before_the_queue_ran_an_earlier_mode_change_is_not_undone_by_it(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);

        $this->post('game', 'changeMode', ['mode' => self::TEAM_SURVIVAL]);
        $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]);
        self::assertSame(
            ['RecalculateScores:true', 'RecalculateSkills:true', 'RecalculateSkills:true'],
            $this->runQueuedTasks(),
        );

        $after = $this->state('game');
        self::assertSame(['SOLO', self::DEATHMATCH], [$after['gameType'], $after['mode']['id']]);
        self::assertSame([1 => 49100, 2 => 0], self::teamScores($after));
        self::assertSame(array_fill_keys(array_keys($after['players']), 0), self::column($after, 'scoreBonus'));
    }

    #[Test]
    public function a_group_set_before_a_change_to_solo_survives_the_queued_tasks_of_both(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $group = $this->newGroup('Hand edit group');

        $this->post('game', 'group', ['groupId' => $group]);
        $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]);
        self::assertSame(['RecalculateSkills:true', 'SyncGame:false', 'RecalculateSkills:true'], $this->runQueuedTasks());

        $after = $this->state('game');
        self::assertSame(['SOLO', 'Hand edit group'], [$after['gameType'], $after['group']]);
        self::assertSame(array_fill_keys(array_keys($after['players']), 1), self::column($after, 'team'));
        self::assertFalse($after['sync']);
        $this->assertGolden('evo5-group-then-solo', $after);
    }

    /** @return Generator<string, array{string, int}> */
    public static function repeated(): Generator {
        yield 'made solo' => [self::TEAM_EVO5, self::DEATHMATCH];
        yield 'between team modes' => [self::TEAM_EVO5, self::TEAM_SURVIVAL];
        yield 'a bonus mode on a solo game' => [self::SOLO_EVO6, self::SURVIVAL];
    }

    #[Test]
    #[DataProvider('repeated')]
    public function the_same_mode_change_again_changes_nothing_but_marks_the_game_unsent(string $fixture, int $mode): void {
        $this->arrange(['game' => $fixture]);
        $this->post('game', 'changeMode', ['mode' => $mode]);
        $this->runQueuedTasks();
        $once = $this->state('game');
        $this->markSent('game');

        self::assertSame(200, $this->post('game', 'changeMode', ['mode' => $mode])[0]);
        self::assertSame(['RecalculateScores:true', 'RecalculateSkills:true'], $this->runQueuedTasks());

        $twice = $this->state('game');
        self::assertFalse($twice['sync']);
        unset($once['sync'], $twice['sync']);
        self::assertSame($once, $twice);
    }

    #[Test]
    public function importing_the_result_file_again_silently_undoes_a_hand_made_mode_change(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $before = $this->state('game');
        $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]);
        $this->runQueuedTasks();
        $this->markSent('game');
        $this->cachePrint('game');

        $this->importAgain('game', self::TEAM_EVO5);

        $after = $this->state('game');
        self::assertFalse($after['sync']);
        self::assertSame(0, $this->cachedPrints());
        // Everything else is what the first import stored, the skill too.
        self::assertSame(['sync' => false] + $before, ['sync' => $after['sync']] + $after);
        // The import, unlike the hand edits, tells the browsers.
        self::assertContains('game-imported', array_column($this->hub->published, 'type'));
    }

    #[Test]
    public function importing_the_file_again_keeps_a_hand_set_group_of_a_game_whose_file_names_a_group(): void {
        $this->arrange(['game' => self::TEAM_EVO6]);
        $this->post('game', 'group', ['groupId' => $this->newGroup('Hand edit group')]);
        $this->runQueuedTasks();

        $this->importAgain('game', self::TEAM_EVO6);

        self::assertSame('Hand edit group', $this->state('game')['group']);
    }

    #[Test]
    public function importing_the_file_again_takes_a_hand_set_group_from_a_game_whose_file_names_none_fault(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->post('game', 'group', ['groupId' => $this->newGroup('Hand edit group')]);
        $this->runQueuedTasks();
        self::assertSame('Hand edit group', $this->state('game')['group']);

        $this->importAgain('game', self::TEAM_EVO5);

        self::assertNull($this->state('game')['group']);
    }

    protected function tearDown(): void {
        if ($this->results !== null) {
            array_map(unlink(...), glob($this->results . '/*') ?: []);
            rmdir($this->results);
            $this->results = null;
        }
        $this->tearDownHandEdits();
    }

    /**
     * The "import from the file again" button of the games list.
     */
    private function importAgain(string $name, string $fixture): void {
        $this->results = sys_get_temp_dir() . '/lac-hand-edits-' . uniqid('', true);
        mkdir($this->results);
        $game = $this->world()->game($name);
        copy(ROOT . 'tests/Golden/games/' . $fixture . '.game', $this->results . '/' . $game->resultsFile . '.game');
        $response = InProcessClient::send(
            'POST',
            '/api/results/import/' . $game->code,
            json_encode(['dir' => $this->results], JSON_THROW_ON_ERROR),
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->runQueuedTasks();
    }
}
