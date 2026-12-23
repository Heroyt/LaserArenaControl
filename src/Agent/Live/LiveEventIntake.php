<?php

declare(strict_types=1);

namespace App\Agent\Live;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Psr\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use Throwable;

/**
 * Takes the `liveEvent` messages of an agent (LAC-90, AG-30): drops repeats, counts the events that never arrived, keeps
 * the state of each game and the last events of it, and tells the {@see LiveEventPublisher}.
 *
 * `seq` numbers the events of one run of the agent from 1. The agent resends a batch when LAC's answer got lost, so an
 * event at or below the last `seq` is a repeat and is ignored; a jump is a gap, counted as lost events. The first
 * event LAC sees of a run is never a gap: LAC may simply have started listening in the middle of it.
 *
 * A resend can arrive while the first request is still running on another worker, so the whole read, decide and
 * write of one system runs under a lock, and the state, the game states and the event lists are written in one
 * transaction ({@see LiveStateStore::commit()}): a repeat either sees all of a batch or none of it.
 *
 * It holds no state of its own, so it is safe in a long-running worker.
 */
readonly class LiveEventIntake
{
    /** An event that arrives later than this after the agent saw it is a replay of the agent's buffer. */
    public const int REPLAY_AFTER_SECONDS = 10;
    /** The lock is released by then even when the worker dies holding it. */
    public const float LOCK_TTL_SECONDS = 15.0;

    public function __construct(
        private LiveStateStore     $store,
        private LiveEventPublisher $publisher,
        private ClockInterface     $clock,
        private LockFactory        $locks,
        private ?LiveRulesSource   $rules = null,
        private ?LiveHiddenEnd     $hiddenEnd = null,
    ) {
    }

    /**
     * @param array<string, mixed> $message A `liveEvent` message
     * @return bool Whether it was a valid, new event
     */
    public function acceptMessage(int $systemId, string $run, array $message): bool {
        $event = LiveEvent::fromMessage($message);
        return $event !== null && $this->accept($systemId, $run, [$event]) === 1;
    }

    /**
     * @param list<LiveEvent> $events In the order the agent sent them
     * @return int How many of them were new
     */
    public function accept(int $systemId, string $run, array $events): int {
        if ($events === []) {
            return 0;
        }

        $lock = $this->locks->createLock('live-intake-' . $systemId, self::LOCK_TTL_SECONDS);
        $lock->acquire(true);
        try {
            $updates = $this->apply($systemId, $run, $events);
        } finally {
            $lock->release();
        }

        foreach ($updates as $update) {
            try {
                $this->publisher->publish($update);
            } catch (Throwable) {
                // The screens are not worth losing the state for; they read the stored state as well.
            }
        }

        return count($updates);
    }

    /**
     * @param list<LiveEvent> $events
     * @return list<LiveUpdate> One per new event
     */
    private function apply(int $systemId, string $run, array $events): array {
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
        $system = $this->store->system($systemId);
        if ($system === null || $system->run !== $run) {
            $system = new LiveSystemState($systemId, $run);
        }

        $lastSeq = $system->lastSeq;
        $lost = $system->lostEvents;
        $dropped = $system->dropped;
        $merged = $system->merged;
        $peers = null;
        $current = $system->currentGameSeq;
        /** @var array<int, LiveGameState> $games */
        $games = [];
        /** @var array<int, list<LiveEvent>> $ring */
        $ring = [];
        /** @var array<int, true> $phaseChanged Games whose file the console has just saved again */
        $phaseChanged = [];
        /** @var list<LiveUpdate> $updates */
        $updates = [];

        foreach ($events as $event) {
            if ($lastSeq > 0 && $event->seq <= $lastSeq) {
                continue; // a repeat
            }
            $gap = $lastSeq > 0 ? $event->seq - $lastSeq - 1 : 0;
            $lastSeq = $event->seq;
            $lost += $gap;
            // A gap the agent did not explain by replacing snapshots, or events it says it dropped: hits may be missing.
            $missed = $gap > max(0, ($event->merged ?? $merged) - $merged) || ($event->dropped ?? 0) > $dropped;
            $dropped = max($dropped, $event->dropped ?? 0);
            $merged = max($merged, $event->merged ?? 0);
            $replayed = $this->isReplay($event);

            if ($event->event === 'peers') {
                $list = $event->data['peers'] ?? [];
                $peers = is_array($list) ? array_slice(array_values($list), 0, 50) : [];
                $updates[] = new LiveUpdate($systemId, $run, null, $event, $replayed);
                continue;
            }

            $gameSeq = $event->gameSeq ?? $current;
            if ($gameSeq === null) {
                // An event of a game LAC has not heard of yet cannot be placed; it still counts as seen.
                $updates[] = new LiveUpdate($systemId, $run, null, $event, $replayed);
                continue;
            }
            $game = $games[$gameSeq] ?? $this->store->game($systemId, $run, $gameSeq) ?? new LiveGameState($systemId, $run, $gameSeq);
            $games[$gameSeq] = $game->apply($event, $now, $gap, $missed);
            if ($event->event === 'phase') {
                $phaseChanged[$gameSeq] = true;
            }
            if ($current === null || $gameSeq > $current) {
                $current = $gameSeq;
            }
            if ($event->event !== 'ranking') {
                $ring[$gameSeq][] = $event;
            }
            $updates[] = new LiveUpdate($systemId, $run, $gameSeq, $event, $replayed);
        }

        if ($updates === []) {
            return [];
        }

        if ($this->rules !== null) {
            foreach ($games as $gameSeq => $game) {
                if ($game->game !== null && ($game->rules === null || isset($phaseChanged[$gameSeq]))) {
                    $rules = $this->rules->rulesFor($systemId, $game->game, $game->gameStart ?? $game->lastAt);
                    $games[$gameSeq] = $game->withRules($rules?->toArray());
                }
            }
        }

        $this->store->commit(
            $system->with($lastSeq, $lost, $peers, $current, $now, $dropped, $merged),
            array_values($games),
            $ring,
        );

        $minutes = $this->hiddenEnd?->minutes() ?? 0;
        if ($minutes > 0) {
            $at = $this->clock->now();
            foreach ($updates as $index => $update) {
                $game = $update->gameSeq === null ? null : $games[$update->gameSeq] ?? null;
                if ($game !== null && LiveGameView::isSecret(LiveGameView::remaining($game, $at), $minutes)) {
                    $updates[$index] = new LiveUpdate($systemId, $run, $update->gameSeq, $update->event, $update->replayed, true);
                }
            }
        }

        return $updates;
    }

    private function isReplay(LiveEvent $event): bool {
        if ($event->at === null) {
            return false;
        }
        try {
            $observed = new DateTimeImmutable($event->at);
        } catch (Exception) {
            return false;
        }
        return $this->clock->now()->getTimestamp() - $observed->getTimestamp() > self::REPLAY_AFTER_SECONDS;
    }
}
