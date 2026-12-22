<?php

declare(strict_types=1);

namespace App\Services\LaserLiga\Outbox;

use App\Competition\Models\Tournament;
use App\Competition\Services\TournamentProvider;
use App\GameModels\Factory\GameFactory;
use App\Services\LaserLiga\LigaApi;
use Lsr\Db\DB;
use Lsr\Orm\Exceptions\ModelNotFoundException;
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
        private readonly TournamentProvider $tournaments,
        private readonly LockFactory        $lockFactory,
        private readonly ClockInterface     $clock,
        private readonly LoggerInterface    $logger,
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
            OutboxKind::GAME       => $this->sendGame($entry),
            OutboxKind::TOURNAMENT => $this->sendTournament($entry),
            OutboxKind::MUSIC      => $this->complete($entry, $this->api->syncMusicModes()),
            OutboxKind::VESTS      => $this->complete($entry, $this->api->syncVests()),
        };
    }

    private function complete(OutboxEntry $entry, bool $accepted): void {
        if ( ! $accepted) {
            throw new RuntimeException('LaserLiga did not accept the ' . $entry->kind->value . '.');
        }
        $this->repository->delivered($entry);
    }

    private function sendGame(OutboxEntry $entry): void {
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
            if ($this->repository->delivered($entry)) {
                DB::update($game::TABLE, ['sync' => 1], ['[code] = %s', $entry->entity]);
            }
            return true;
        });
        $game->clearCache();
    }

    private function sendTournament(OutboxEntry $entry): void {
        try {
            $tournament = Tournament::get((int) $entry->entity);
        } catch (ModelNotFoundException) {
            $this->repository->delivered($entry);
            return;
        }
        // Only published tournaments are queued; one unpublished meanwhile has nowhere to go.
        if ( ! isset($tournament->idPublic)) {
            $this->repository->delivered($entry);
            return;
        }

        $this->complete($entry, $this->tournaments->pushGames($tournament));
    }
}
