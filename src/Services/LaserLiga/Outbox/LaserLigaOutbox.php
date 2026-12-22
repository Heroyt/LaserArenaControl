<?php

declare(strict_types=1);

namespace App\Services\LaserLiga\Outbox;

use App\Services\FeatureConfig;
use Dibi\Exception;
use Lsr\Core\Config;
use Psr\Clock\ClockInterface;

/**
 * The durable queue of what LAC has to send to LaserLiga (LAC-16), on the side of those who make changes. Switched on
 * with the environment variable `LIGA_OUTBOX`; off, LAC sends directly as before and nothing is written here.
 *
 * Writing a row is part of the change: call it inside the transaction that makes the change. {@see OutboxDelivery}
 * sends the rows. The payload is built at delivery, from the data as it is then.
 */
class LaserLigaOutbox
{
    public function __construct(
        private readonly Config           $config,
        private readonly FeatureConfig    $features,
        private readonly OutboxRepository $repository,
        private readonly ClockInterface   $clock,
    ) {
    }

    public function isEnabled(): bool {
        return filter_var($this->config->getConfig('ENV')['LIGA_OUTBOX'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && $this->features->isFeatureEnabled('liga');
    }

    /**
     * @throws Exception
     */
    public function enqueueGame(string $code): void {
        $this->repository->enqueue(OutboxKind::GAME, $code, $this->clock->now());
    }

    /**
     * For a game found unsent: does not restart the backoff of one that is already waiting.
     *
     * @throws Exception
     */
    public function enqueueMissingGame(string $code): void {
        $this->repository->enqueueMissing(OutboxKind::GAME, $code, $this->clock->now());
    }

    /**
     * @throws Exception
     */
    public function enqueueTournament(int $id): void {
        $this->repository->enqueue(OutboxKind::TOURNAMENT, (string) $id, $this->clock->now());
    }

    /**
     * @throws Exception
     */
    public function enqueueMusic(): void {
        $this->repository->enqueue(OutboxKind::MUSIC, OutboxKind::ALL, $this->clock->now());
    }

    /**
     * @throws Exception
     */
    public function enqueueVests(): void {
        $this->repository->enqueue(OutboxKind::VESTS, OutboxKind::ALL, $this->clock->now());
    }

    /**
     * @throws Exception
     */
    public function status(): OutboxStatus {
        return $this->repository->status();
    }
}
