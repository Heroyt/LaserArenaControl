<?php

declare(strict_types=1);

namespace App\Agent\Live;

/**
 * Where the workers share the live state. Everything in it is bounded: a game's event ring has a fixed length and
 * every record expires, so a long-running worker or a Redis that is never flushed does not grow.
 */
interface LiveStateStore
{
    /** The longest list of events kept for one game; the oldest fall off. */
    public const int MAX_EVENTS_PER_GAME = 1000;

    public function system(int $systemId): ?LiveSystemState;

    public function game(int $systemId, string $run, int $gameSeq): ?LiveGameState;

    /**
     * Write the result of one batch in one step: nobody sees the system state of a batch without its game states and
     * event lists, so a resent batch is either a repeat of all of it or new.
     *
     * @param list<LiveGameState> $games The games the batch touched
     * @param array<int, list<LiveEvent>> $events New events to keep by `gameSeq`, in arrival order (a `ranking` is not kept
     *                                            here: the game state holds the last one)
     * @param list<int> $whole Games whose list is not cut to {@see MAX_EVENTS_PER_GAME} now: in the hidden end of a game
     *                         the events the public sees are its oldest, and how many fall off would tell what goes on
     */
    public function commit(LiveSystemState $system, array $games, array $events, array $whole = []): void;

    /**
     * @return list<LiveEvent> The kept events with `seq` above $afterSeq, oldest first, at most $limit
     */
    public function events(int $systemId, string $run, int $gameSeq, int $afterSeq = 0, int $limit = 500): array;
}
