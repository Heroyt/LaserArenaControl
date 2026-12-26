<?php

declare(strict_types=1);

namespace Tests\Integration;

use Generator;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\HandEdits\EditsFinishedGames;

/**
 * Characterisation of what the hand edits of a finished game refuse, before the games move to new tables. Tests named
 * `..._fault` pin behaviour that looks wrong.
 */
final class HandEditErrorsTest extends TestCase
{
    use EditsFinishedGames;

    private const array CHANGED = [200, ['message' => 'Game mode changed']];

    /** @return Generator<string, array{string, array<string, mixed>|null}> */
    public static function edits(): Generator {
        yield 'change of the mode' => ['changeMode', ['mode' => self::DEATHMATCH]];
        yield 'recalculation of scores' => ['recalcScores', null];
        yield 'recalculation of skill' => ['recalcSkill', null];
        yield 'change of the group' => ['group', ['groupId' => 0]];
    }

    /** @param array<string, mixed>|null $body */
    #[Test]
    #[DataProvider('edits')]
    public function an_unknown_game_is_not_found(string $action, ?array $body): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $before = $this->state('game');

        [$status, $answer] = $this->postCode('gunknown', $action, $body);

        self::assertSame([404, 'Game not found'], [$status, $answer['title']]);
        self::assertSame([], $this->runQueuedTasks());
        self::assertSame($before, $this->state('game'));
    }

    /** @return Generator<string, array{array<string, mixed>|null}> */
    public static function invalidModes(): Generator {
        yield 'no body' => [null];
        yield 'no mode' => [[]];
        yield 'zero' => [['mode' => 0]];
        yield 'negative' => [['mode' => -1]];
        yield 'a word' => [['mode' => 'solo']];
    }

    /** @param array<string, mixed>|null $body */
    #[Test]
    #[DataProvider('invalidModes')]
    public function a_mode_id_that_is_not_a_positive_number_is_refused(?array $body): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $before = $this->state('game');

        [$status, $answer] = $this->post('game', 'changeMode', $body);

        self::assertSame([400, 'Invalid game mode ID'], [$status, $answer['title']]);
        self::assertSame([], $this->runQueuedTasks());
        self::assertSame($before, $this->state('game'));
    }

    #[Test]
    public function an_unknown_mode_is_accepted_empties_the_stored_mode_and_the_queue_puts_the_old_one_back_fault(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->post('game', 'changeMode', ['mode' => self::TMA]);
        $this->runQueuedTasks();
        $once = $this->state('game');
        $this->markSent('game');

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => 999999]));

        // Without a jobs worker the game stays without a mode.
        self::assertNull($this->storedMode());
        self::assertSame(['RecalculateScores:true', 'RecalculateSkills:true'], $this->runQueuedTasks());
        self::assertSame(self::TMA, $this->storedMode());
        $after = $this->state('game');
        self::assertFalse($after['sync']);
        self::assertSame(self::column($once, 'score'), self::column($after, 'score'));
    }

    private function storedMode(): ?int {
        $mode = DB::select('evo5_games', '[id_mode]')->where('[code] = %s', $this->world()->code('game'))->fetchSingle(false);
        return $mode === null ? null : (int) $mode;
    }

    #[Test]
    public function an_unknown_mode_for_a_solo_game_changes_nothing_but_the_answer_says_it_did_fault(): void {
        $this->arrange(['game' => self::SOLO_EVO5]);
        $before = $this->state('game');

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => 999999]));

        self::assertSame([], $this->runQueuedTasks());
        self::assertSame($before, $this->state('game'));
    }

    #[Test]
    public function a_mode_of_another_system_changes_nothing_but_the_answer_says_it_did_fault(): void {
        $this->addMode(9102, 'Hand edit EVO-6 only', 'evo6');
        $this->arrange(['game' => self::TEAM_EVO5]);
        $before = $this->state('game');
        $this->cachePrint('game');

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => 9102]));

        self::assertSame([], $this->runQueuedTasks());
        self::assertSame($before, $this->state('game'));
        self::assertSame(2, $this->cachedPrints());
        $this->assertNoEvents();
    }

    #[Test]
    public function a_game_without_teams_is_not_made_solo_but_the_answer_says_the_mode_changed_fault(): void {
        $this->arrangeWithoutTeams();
        $before = $this->state('game');

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]));

        self::assertSame([], $this->runQueuedTasks());
        self::assertSame($before, $this->state('game'));
    }

    #[Test]
    public function a_game_without_teams_takes_another_team_mode_and_its_players_are_recalculated(): void {
        $this->arrangeWithoutTeams();
        $before = $this->state('game');

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => self::TMA]));
        self::assertSame(['RecalculateScores:true', 'RecalculateSkills:true'], $this->runQueuedTasks());

        $after = $this->state('game');
        self::assertSame([], $after['teams']);
        self::assertSame(self::TMA, $after['mode']['id']);
        self::assertSame(
            [1 => 375, 2 => 300, 3 => 14900, 4 => 5150, 5 => 125, 6 => -250, 7 => 2125, 8 => 350, 9 => 1650, 10 => 14950, 11 => 225],
            self::column($after, 'score'),
        );
        self::assertNotSame(self::column($before, 'skill'), self::column($after, 'skill'));
        self::assertFalse($after['sync']);
        $this->assertGolden('evo5-without-teams-to-tma', $after);
    }

    /** A finished game whose teams are gone: no result file of the fixtures stores one. */
    private function arrangeWithoutTeams(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $game = $this->world()->game('game');
        DB::update('evo5_players', ['id_team' => null], ['[id_game] = %i', $game->id]);
        DB::delete('evo5_teams', ['[id_game] = %i', $game->id]);
        $game->clearCache();
        self::assertSame([], $this->state('game')['teams']);
    }
}
