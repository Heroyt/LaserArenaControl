<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Game\Infrastructure\DibiTimelineRepository;
use Lsr\Core\App;
use Lsr\LgDomain\Repository\TimelineRepository;
use Lsr\LgDomain\Testing\TimelineRepositoryTestCase;
use Lsr\LgDomain\Timeline\HitEvent;
use Lsr\LgDomain\Timeline\Timeline;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\UnifiedGamesSandbox;

/**
 * The timeline repository of LAC against the package's contract, taken from the container.
 *
 * Needs the database installed (`bin/console install`); run with `composer test:integration`. Every test runs in a
 * transaction that is rolled back.
 */
final class DibiTimelineRepositoryTest extends TimelineRepositoryTestCase
{
    use UnifiedGamesSandbox;

    private int $games = 0;

    protected function createRepository(): TimelineRepository {
        $repository = App::getServiceByType(TimelineRepository::class);
        self::assertInstanceOf(DibiTimelineRepository::class, $repository);

        return $repository;
    }

    protected function createGameId(): int {
        $this->db->insert('games', ['system' => 'evo6', 'code' => 'timeline' . ++$this->games, 'start' => '2026-12-01 10:00:00']);

        return $this->db->getInsertId();
    }

    /** A long game has more events than one insert statement takes. */
    #[Test]
    public function every_event_of_a_long_timeline_is_stored(): void {
        $repository = $this->createRepository();
        $game = $this->createGameId();
        $events = [];
        for ($seq = 1; $seq <= 1201; $seq++) {
            $events[] = new HitEvent($seq, $seq * 10, 1, 2);
        }

        $repository->save($game, new Timeline($events));

        self::assertEquals($events, $repository->find($game)?->events);
    }
}
