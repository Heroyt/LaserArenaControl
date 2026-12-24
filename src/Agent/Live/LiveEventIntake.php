<?php

declare(strict_types=1);

namespace App\Agent\Live;

use App\Agent\Timeline\GameTimelines;
use App\Services\EventService;
use DateTimeImmutable;
use DateTimeInterface;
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
    /** A result file that gave no rules this many times in a row is not read again until it changes. */
    public const int MAX_FAILED_READS = 10;
    /** The start in a result file and the one the feed reports of the same game are at most this far apart. */
    public const int SAME_GAME_START_SECONDS = 300;

    public function __construct(
        private LiveStateStore     $store,
        private LiveEventPublisher $publisher,
        private ClockInterface     $clock,
        private LockFactory        $locks,
        private ?LiveRulesSource   $rules = null,
        private ?LiveHiddenEnd     $hiddenEnd = null,
        private ?EventService      $events = null,
        private ?LiveSystemDirectory $systems = null,
        private ?GameTimelines       $timelines = null,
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

        // Read before the lock and before anything is stored: a slow share must not outlive the lock, and a failure here
        // leaves the batch to be sent again instead of half done.
        $minutes = $this->hiddenEnd?->minutes() ?? 0;
        $files = $this->readRules($systemId, $run, $events);

        $lock = $this->locks->createLock('live-intake-' . $systemId, self::LOCK_TTL_SECONDS);
        $lock->acquire(true);
        try {
            [$updates, $started, $late] = $this->apply($systemId, $run, $events, $files, $minutes);
        } finally {
            $lock->release();
        }

        // A gate showing other results has nothing else to tell it that the next game is being played.
        if ($started) {
            $this->events?->trigger('gate-reload', ['type' => 'live-playing', 'time' => $this->clock->now()->getTimestamp()]);
        }

        foreach ($updates as $update) {
            try {
                $this->publisher->publish($update);
            } catch (Throwable) {
                // The screens are not worth losing the state for; they read the stored state as well.
            }
        }

        // After the screens were told: events of games whose results are already imported
        if ($late !== []) {
            $this->timelines?->extend($systemId, $run, $late);
        }

        return count($updates);
    }

    /**
     * The console can write a game's result file seconds after the start, and until the next event nothing would read it:
     * the agent's state, which comes with every heartbeat, does.
     *
     * @param string|null $file The game's result file as the state names it
     */
    public function refreshRules(int $systemId, string $run, ?string $file): void {
        if ($this->rules === null) {
            return;
        }
        $lock = $this->locks->createLock('live-intake-' . $systemId, self::LOCK_TTL_SECONDS);
        $lock->acquire(true);
        try {
            $system = $this->store->system($systemId);
            if ($system === null || $system->run !== $run || $system->currentGameSeq === null) {
                return;
            }
            $game = $this->store->game($systemId, $run, $system->currentGameSeq);
            if ($game === null || $game->rules !== null || $game->phase !== 'playing') {
                return;
            }
            $file = $game->game ?? $file;
            // Only the game's start tells its file from one of an older game with the same number.
            $start = $game->gameStart ?? $game->start;
            if ($file === null || $start === null) {
                return;
            }
            $version = $this->rules->version($systemId, $file);
            $rules = $version === null ? null : $this->rules->rulesFor($systemId, $file, $start);
            if ($rules !== null) {
                $this->store->commit($system, [$game->withRules($rules->toArray(), $version, $file)], []);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * The result file of a game has been imported, or gives no results (nobody shot): the screens stop waiting for the
     * results of that game. The file name
     * alone does not tell two systems of one type apart, so the game must also have started when the file says.
     */
    public function resultsImported(string $systemType, string $resultsFile, ?DateTimeInterface $start): void {
        $name = pathinfo($resultsFile, PATHINFO_FILENAME);
        foreach (array_keys($this->systems?->ofTypes([$systemType]) ?? []) as $systemId) {
            $lock = $this->locks->createLock('live-intake-' . $systemId, self::LOCK_TTL_SECONDS);
            $lock->acquire(true);
            try {
                $system = $this->store->system($systemId);
                $game = $system?->currentGameSeq === null ? null : $this->store->game($systemId, $system->run, $system->currentGameSeq);
                if ($game?->game === null || pathinfo($game->game, PATHINFO_FILENAME) !== $name) {
                    continue;
                }
                $began = LiveGameView::parse($game->gameStart ?? $game->start, $this->clock->now()->getTimezone());
                if (
                    $start !== null && $began !== null
                    && abs($start->getTimestamp() - $began->getTimestamp()) > self::SAME_GAME_START_SECONDS
                ) {
                    continue;
                }
                $this->store->commit($system, [$game->withResultsImported()], []);
            } finally {
                $lock->release();
            }
        }
    }

    /**
     * The rules of the games of the batch whose result file is new or has changed since it was last read.
     *
     * @param list<LiveEvent> $events
     * @return array<string, array{string, LiveRules|null}> Version and rules by file name
     */
    private function readRules(int $systemId, string $run, array $events): array {
        if ($this->rules === null) {
            return [];
        }
        $games = [];
        foreach ($events as $event) {
            if ($event->game !== null && $event->game !== '') {
                $time = $event->gameStart ?? (is_string($event->data['at'] ?? null) ? $event->data['at'] : $event->at);
                $games[$event->game] = [$event->gameSeq, $time];
            }
        }
        if ($games === []) {
            return [];
        }
        $system = $this->store->system($systemId);
        $files = [];
        foreach ($games as $game => [$gameSeq, $time]) {
            $version = $this->rules->version($systemId, $game);
            if ($version === null) {
                continue;
            }
            $gameSeq ??= $system?->currentGameSeq;
            $known = $system !== null && $system->run === $run && $gameSeq !== null
                ? $this->store->game($systemId, $run, $gameSeq)
                : null;
            // What is remembered of the file: its version once read, `version#failures` while it gives nothing (a read
            // may fail while the console writes it or the share hiccups).
            [$seen, $failures] = explode('#', ($known?->game === $game ? $known->rulesVersion : null) ?? '') + [1 => null];
            if ($seen === $version && ($failures === null || (int) $failures >= self::MAX_FAILED_READS)) {
                continue;
            }
            $rules = $this->rules->rulesFor($systemId, $game, $time);
            $files[$game] = [
                $rules !== null ? $version : $version . '#' . (($seen === $version ? (int) $failures : 0) + 1),
                $rules,
            ];
        }
        return $files;
    }

    /**
     * @param list<LiveEvent> $events
     * @param array<string, array{string, LiveRules|null}> $files
     * @return array{list<LiveUpdate>, bool, list<int>} One update per new event, whether a game has just started to be
     *                                             played, and the games of the feed whose events were kept
     */
    private function apply(int $systemId, string $run, array $events, array $files, int $minutes): array {
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
        $system = $this->store->system($systemId);
        if ($system === null || $system->run !== $run) {
            $system = new LiveSystemState($systemId, $run, runningUntil: $system?->runningUntil);
        }
        $runningUntil = $system->runningUntil;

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
        /** @var list<LiveUpdate> $updates */
        $updates = [];
        $started = false;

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
                // What was lost before it may have been hits of the running game.
                $running = $current === null ? null : $games[$current] ?? $this->store->game($systemId, $run, $current);
                if ($missed && $running !== null) {
                    $games[$current] = $running->withMissed($event->at);
                }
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
            // Joined while it was being played (the agent restarted): it ends when the game seen before was to end.
            if (
                $game->lastSeq === 0 && $game->plannedEnd === null && $runningUntil !== null
                && ! ($event->event === 'phase' && in_array($event->data['phase'] ?? null, ['setup', 'entry'], true))
                // The agent sent this time: one that says nothing must not fail the batch, again on every resend.
                && LiveGameView::parse($runningUntil, $this->clock->now()->getTimezone()) > $this->clock->now()
            ) {
                $game = $game->withPlannedEnd($runningUntil);
            }
            // Before the hits are applied, which tell teammates by the rules.
            if ($game->game === null && isset($files[$event->game ?? ''])) {
                [$version, $rules] = $files[$event->game ?? ''];
                $game = $game->withRules($rules?->toArray(), $version);
            }
            $applied = $game->apply($event, $now, $gap, $missed);
            $games[$gameSeq] = $minutes > 0 ? $applied->freezing($game, $this->clock->now(), $minutes) : $applied;
            if ($current === null || $gameSeq > $current) {
                $current = $gameSeq;
            }
            if ( ! $replayed && $gameSeq === $current && $game->phase !== 'playing' && $games[$gameSeq]->phase === 'playing') {
                $started = true;
            }
            if ($event->event !== 'ranking') {
                $ring[$gameSeq][] = $event;
            }
            $updates[] = new LiveUpdate($systemId, $run, $gameSeq, $event, $replayed);
        }

        if ($updates === []) {
            return [[], false, []];
        }

        foreach ($games as $gameSeq => $game) {
            if (isset($files[$game->game ?? ''])) {
                [$version, $rules] = $files[$game->game ?? ''];
                $games[$gameSeq] = $game->withRules($rules?->toArray(), $version);
            }
        }
        $played = $current === null ? null : $games[$current] ?? null;
        if ($played !== null) {
            $runningUntil = match ($played->phase) {
                'over', 'results', 'idle', 'setup' => null,
                default => $played->plannedEnd ?? $runningUntil,
            };
        }

        // What the public is not to know of: the games in their hidden end now. An event of no game (the peers of the
        // bus) is one of the current game's: its number too would tell how much goes on.
        $secret = [];
        if ($minutes > 0) {
            $at = $this->clock->now();
            $running = $current === null ? null : $games[$current] ?? $this->store->game($systemId, $run, $current);
            foreach ($updates as $index => $update) {
                $gameSeq = $update->gameSeq ?? $current;
                $game = $update->gameSeq === null ? $running : $games[$update->gameSeq] ?? null;
                if ($gameSeq !== null && $game !== null && LiveGameView::isSecret(LiveGameView::remaining($game, $at), $minutes)) {
                    $secret[$gameSeq] = $gameSeq;
                    $updates[$index] = new LiveUpdate($systemId, $run, $update->gameSeq, $update->event, $update->replayed, true);
                }
            }
        }

        // Kept before the batch is confirmed: a failure here has the agent send it again
        $late = $this->timelines?->keep($systemId, $run, $ring) ?? [];

        $this->store->commit(
            $system->with($lastSeq, $lost, $peers, $current, $now, $dropped, $merged, $runningUntil),
            array_values($games),
            $ring,
            array_values($secret),
        );

        return [$updates, $started, $late];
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
