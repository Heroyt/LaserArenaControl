<?php

declare(strict_types=1);

namespace App\Agent\Timeline;

use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveEventIntake;
use App\Agent\Live\LiveSystemDirectory;
use App\Core\Telemetry\Telemetry;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\Game;
use Lsr\LgDomain\Repository\TimelineRepository;
use Lsr\LgDomain\Timeline\HitCompleteness;
use Lsr\LgDomain\Timeline\Timeline;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Throwable;

/**
 * The stored timelines of the games: kept events become `game_events` when a game's result file is imported, and again
 * when more events of it arrive later. Building again replaces the timeline, so every way in may repeat.
 *
 * A game without events is a normal game; nothing here may fail an import.
 */
readonly class GameTimelines
{
    /** Kept events older than this are removed (D-154: recordings for about 30 days). */
    public const int KEPT_DAYS = 30;

    private LoggerInterface $logger;

    public function __construct(
        private LiveEventArchive    $archive,
        private TimelineRepository  $timelines,
        private LiveSystemDirectory $systems,
        private LockFactory         $locks,
        private ClockInterface      $clock,
        ?LoggerInterface            $logger = null,
    ) {
        $this->logger = $logger ?? Telemetry::logger(LOG_DIR, 'timeline');
    }

    /**
     * Keep the events of a batch of the live feed, under the intake's lock of the system. A failure fails the batch, so the
     * agent sends it again.
     *
     * @param array<int, list<LiveEvent>> $games Events by the game of the feed (`gameSeq`)
     * @return list<string> Codes of imported games that got more events, for {@see self::extend()}
     */
    public function keep(int $systemId, string $run, array $games): array {
        $kept = $this->archive->keep($systemId, $run, $games, $this->clock->now());

        return $kept === [] ? [] : $this->archive->codesOf($systemId, $run, $kept);
    }

    /**
     * Build the timelines of imported games again, with the events that arrived after their import.
     *
     * @param list<string> $gameCodes
     */
    public function extend(array $gameCodes): void {
        foreach ($gameCodes as $code) {
            try {
                $game = GameFactory::getByCode($code);
                if ($game === null) {
                    continue;
                }
                $this->locked(
                    array_map(static fn (KeptEvent $event): int => $event->systemId, $this->archive->of($code)),
                    fn () => $this->store($game, $this->archive->of($code)),
                );
            } catch (Throwable $e) {
                $this->logger->error('Failed to add late events to the timeline of the game.', ['code' => $code, 'exception' => $e]);
            }
        }
    }

    /**
     * Store the events of the feed that are of the imported game: the same console game file started at the same time.
     *
     * @template T of \App\GameModels\Game\Team
     * @template P of \App\GameModels\Game\Player
     * @param Game<T, P> $game
     * @param string $file The result file
     * @param string $systemType `evo5`, `evo6`
     */
    public function attach(Game $game, string $file, string $systemType): void {
        $code = $game->code ?? '';
        if ($code === '' || $game->start === null) {
            return;
        }
        try {
            $systems = array_keys($this->systems->ofTypes([$systemType]));
            $this->locked($systems, function () use ($game, $file, $systems): void {
                $events = $this->matching($game, $systems, LiveEventArchive::fileName($file));
                if ($events === null) {
                    return;
                }
                $this->store($game, $events);
            });
        } catch (Throwable $e) {
            $this->logger->error('Failed to store the timeline of the game.', ['code' => $code, 'file' => $file, 'exception' => $e]);
        }
    }

    /**
     * Remove kept events older than {@see self::KEPT_DAYS} days.
     */
    public function cleanUp(): void {
        $removed = $this->archive->prune($this->clock->now()->modify('-' . self::KEPT_DAYS . ' days'));
        if ($removed['events'] > 0) {
            $this->logger->info(
                'Removed ' . $removed['events'] . ' live events of ' . $removed['games'] . ' games of the feed that fit no imported game, older than ' . self::KEPT_DAYS . ' days.',
            );
        }
    }

    /**
     * @template T of \App\GameModels\Game\Team
     * @template P of \App\GameModels\Game\Player
     * @param Game<T, P> $game
     * @param list<int> $systems
     * @return list<KeptEvent>|null The events of the game, none when the feed has none; null when nothing is to be done
     */
    private function matching(Game $game, array $systems, string $fileName): ?array {
        $code = (string) $game->code;
        $feedGames = [];
        foreach ($systems === [] ? [] : $this->archive->candidates($systems, $fileName, $code) as $event) {
            $feedGames[$event->feedGame()][] = $event;
        }
        $events = [];
        $matched = [];
        foreach ($feedGames as $feedGame) {
            $bound = null;
            foreach ($feedGame as $event) {
                $bound ??= $event->gameCode;
            }
            if ($bound === $code || ($bound === null && $game->start !== null && TimelineBuilder::isOf($feedGame, $game->start, $game->end))) {
                $matched[$feedGame[0]->systemId] = true;
                array_push($events, ...$feedGame);
            }
        }
        if (count($matched) > 1) {
            $this->logger->warning(
                'Live events of two systems fit one game; none are stored with it.',
                ['code' => $code, 'systems' => array_keys($matched)],
            );

            return null;
        }

        return $events;
    }

    /**
     * @template T of \App\GameModels\Game\Team
     * @template P of \App\GameModels\Game\Player
     * @param Game<T, P> $game
     * @param list<KeptEvent> $events
     */
    private function store(Game $game, array $events): void {
        $code = (string) $game->code;
        $recorded = $game->start === null ? [] : TimelineBuilder::build($events, $game->start);
        if ($recorded === []) {
            // The kept events are gone, or there never were any: what is stored stays, checked against the hits of now
            $stored = $this->timelines->find($code);
            $recorded = $stored === null ? [] : $stored->events;
            if ($recorded === []) {
                return;
            }
        }
        $timeline = new Timeline($recorded);
        $this->timelines->save($code, new Timeline($timeline->events, HitCompleteness::ofMatrix($timeline->events, self::hits($game))));
        $this->archive->bind($events, $code);
    }

    /**
     * @template T of \App\GameModels\Game\Team
     * @template P of \App\GameModels\Game\Player
     * @param Game<T, P> $game
     * @return array<int, array<int, int>> The hit matrix of the result, by shooter and target vest
     */
    private static function hits(Game $game): array {
        $matrix = [];
        foreach ($game->players->getAll() as $player) {
            foreach ($player->getHitsPlayers() as $hit) {
                $matrix[(int) $player->vest][(int) $hit->playerTarget->vest] = $hit->count;
            }
        }

        return $matrix;
    }

    /**
     * Do it while the intake of none of the systems writes.
     *
     * @param list<int> $systems
     */
    private function locked(array $systems, callable $work): void {
        $systems = array_unique($systems);
        sort($systems);
        $locks = [];
        try {
            foreach ($systems as $system) {
                $lock = $this->locks->createLock('live-intake-' . $system, LiveEventIntake::LOCK_TTL_SECONDS);
                $lock->acquire(true);
                $locks[] = $lock;
            }
            $work();
        } finally {
            foreach ($locks as $lock) {
                $lock->release();
            }
        }
    }
}
