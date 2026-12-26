<?php

declare(strict_types=1);

namespace App\Services\LaserLiga\Outbox;

use App\Game\Application\Query\GameReader;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Infrastructure\DibiLigaState;
use App\GameModels\Factory\GameFactory;
use App\Services\LaserLiga\LigaApi;
use App\Services\LaserLiga\StoredGameSender;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Lock\LockFactory;
use Throwable;

/**
 * Sends the waiting rows of the outbox to LaserLiga, with the API v1 requests LAC has always used. LaserLiga takes a
 * game by its code, so sending a row again (a lost answer, a new change) does not duplicate anything.
 *
 * Tournaments are not queued: LaserLiga creates the groups, games and progressions that arrive without its public ID,
 * and LAC learns those IDs only from the answer, so a blind retry would add them again.
 *
 * A failed row is tried again after 10 s, doubling up to 15 minutes.
 */
class OutboxDelivery
{
    private const string LOCK = 'liga-outbox-delivery';
    private const int LOCK_TTL_SECONDS = 300;
    private const float GAME_TIMEOUT_SECONDS = 15.0;
    private const int FIRST_RETRY_SECONDS = 10;
    private const int MAX_RETRY_SECONDS = 900;
    /** After this many failures in a row the run ends: LaserLiga is likely unreachable, each attempt costs a timeout. */
    private const int MAX_FAILURES_IN_A_ROW = 3;

    public function __construct(
        private readonly LaserLigaOutbox    $outbox,
        private readonly OutboxRepository   $repository,
        private readonly LigaApi            $api,
        private readonly LockFactory        $lockFactory,
        private readonly ClockInterface     $clock,
        private readonly LoggerInterface    $logger,
        private readonly UnifiedGamesSwitch $unified,
        private readonly StoredGameSender   $sender,
        private readonly GameReader         $games,
        private readonly DibiLigaState      $state,
    ) {
    }

    /**
     * @return int How many rows were delivered
     */
    public function deliver(int $limit = 20): int {
        if ( ! $this->outbox->isEnabled()) {
            return 0;
        }

        $lock = $this->lockFactory->createLock(self::LOCK, self::LOCK_TTL_SECONDS);
        if ( ! $lock->acquire()) {
            return 0;
        }

        try {
            // The scheduler process lives long: what is sent must be the data as it is now, not a model loaded before.
            ModelRepository::clearInstances();

            $delivered = 0;
            $failures = 0;
            foreach ($this->repository->due($this->clock->now(), $limit) as $entry) {
                $lock->refresh();
                try {
                    $this->send($entry);
                } catch (Throwable $e) {
                    $delay = min(self::MAX_RETRY_SECONDS, self::FIRST_RETRY_SECONDS * 2 ** min($entry->attempts, 10));
                    $this->repository->failed($entry, $e->getMessage(), $this->clock->now()->modify('+' . $delay . ' seconds'));
                    $this->logger->warning(
                        'LaserLiga outbox: delivery failed, it is tried again later.',
                        ['kind' => $entry->kind->value, 'entity' => $entry->entity, 'attempt' => $entry->attempts + 1, 'exception' => $e],
                    );
                    if (++$failures >= self::MAX_FAILURES_IN_A_ROW) {
                        break;
                    }
                    continue;
                }
                $failures = 0;
                $delivered++;
            }

            return $delivered;
        } finally {
            $lock->release();
        }
    }

    /**
     * Send the row and complete it.
     *
     * @throws Throwable When it was not delivered
     */
    private function send(OutboxEntry $entry): void {
        match ($entry->kind) {
            OutboxKind::GAME  => $this->sendGame($entry),
            OutboxKind::MUSIC => $this->complete($entry, $this->api->syncMusicModes()),
            OutboxKind::VESTS => $this->complete($entry, $this->api->syncVests()),
        };
    }

    private function complete(OutboxEntry $entry, bool $accepted): void {
        if ( ! $accepted) {
            throw new RuntimeException('LaserLiga did not accept the ' . $entry->kind->value . '.');
        }
        $this->repository->delivered($entry);
    }

    private function sendGame(OutboxEntry $entry): void {
        if ($this->unified->enabled) {
            $this->sendStoredGame($entry);
            return;
        }
        // Read it as it is committed: a cache may hold what another process read while the game was being saved.
        GameFactory::getByCode($entry->entity)?->clearCache();
        ModelRepository::clearInstances();
        $game = GameFactory::getByCode($entry->entity);
        if ($game === null) {
            // Deleted meanwhile: nothing to send.
            $this->repository->delivered($entry);
            return;
        }

        if ( ! $this->api->syncGames($game::SYSTEM, [$game], self::GAME_TIMEOUT_SECONDS)) {
            throw new RuntimeException('LaserLiga did not accept the game.');
        }

        // Only the flag is written: the loaded game may be older than the row in the database by now.
        DB::getConnection()->transaction(function () use ($entry, $game): bool {
            // The game's row first, in the order a save locks them: the two wait for each other instead of deadlocking.
            DB::update($game::TABLE, ['sync' => 1], ['[code] = %s', $entry->entity]);
            // False takes the flag back: the game changed since the row was read, so the row stays and is sent again.
            return $this->repository->delivered($entry);
        });
        $game->clearCache();
    }

    /** {@see sendGame()} for a game of the unified tables, which the reader takes from the database, not from a cache. */
    private function sendStoredGame(OutboxEntry $entry): void {
        $stored = $this->games->byCode($entry->entity);
        if ($stored === null) {
            // Deleted meanwhile, or a second copy the migration left out: said, so that no game is lost silently
            $this->logger->warning('LaserLiga outbox: a queued game is not in the unified tables, its row is dropped.', ['code' => $entry->entity]);
            $this->repository->delivered($entry);
            return;
        }
        if ( ! $stored->game->isFinished($this->clock->now())) {
            // Nothing of it can be sent (no end or import time): it stays unsent, and its row goes
            $this->logger->warning('LaserLiga outbox: a queued game is not finished, it is not sent.', ['code' => $entry->entity]);
            $this->repository->delivered($entry);
            return;
        }

        $accepted = $this->sender->deliver([$stored], self::GAME_TIMEOUT_SECONDS);
        if ($accepted === []) {
            throw new RuntimeException('LaserLiga did not accept the game.');
        }

        DB::getConnection()->transaction(function () use ($entry, $accepted): bool {
            // The game's row first, as above
            $this->state->markSynced($accepted, $this->clock->now());
            return $this->repository->delivered($entry);
        });
    }
}
