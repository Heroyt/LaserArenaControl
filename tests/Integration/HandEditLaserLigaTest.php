<?php

declare(strict_types=1);

namespace Tests\Integration;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\HandEdits\EditsFinishedGames;

/**
 * Characterisation of which hand edits of a finished game queue it for LaserLiga when the outbox is on
 * (`LIGA_OUTBOX=true`), before the games move to new tables. Tests named `..._fault` pin behaviour that looks wrong.
 */
final class HandEditLaserLigaTest extends TestCase
{
    use EditsFinishedGames;

    /** @return Generator<string, array{string, array<string, mixed>|null}> */
    public static function atOnce(): Generator {
        yield 'recalculation of scores' => ['recalcScores', null];
        yield 'change to solo' => ['changeMode', ['mode' => self::DEATHMATCH]];
    }

    /** @param array<string, mixed>|null $body */
    #[Test]
    #[DataProvider('atOnce')]
    public function the_game_is_queued_for_liga_within_the_request(string $action, ?array $body): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->switchOutboxOn();

        self::assertSame(200, $this->post('game', $action, $body)[0]);

        self::assertSame(['<game>'], $this->outbox());
    }

    /** @return Generator<string, array{string}> */
    public static function byTheQueue(): Generator {
        yield 'change between team modes' => ['changeMode'];
        yield 'change of the group' => ['group'];
    }

    #[Test]
    #[DataProvider('byTheQueue')]
    public function the_game_is_queued_for_liga_only_when_the_queued_tasks_ran(string $action): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $body = $action === 'group' ? ['groupId' => $this->newGroup('Hand edit group')] : ['mode' => self::TMA];
        $this->switchOutboxOn();

        self::assertSame(200, $this->post('game', $action, $body)[0]);
        self::assertSame([], $this->outbox());

        $this->runQueuedTasks();
        self::assertSame(['<game>'], $this->outbox());
    }

    #[Test]
    public function a_recalculation_of_skill_does_not_queue_the_game_for_liga_fault(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $before = $this->state('game');
        $this->switchOutboxOn();

        $this->post('game', 'recalcSkill');
        $this->runQueuedTasks();

        self::assertNotSame(self::column($before, 'skill'), self::column($this->state('game'), 'skill'));
        self::assertSame([], $this->outbox());
    }
}
