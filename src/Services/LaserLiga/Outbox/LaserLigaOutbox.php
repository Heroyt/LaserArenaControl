<?php

declare(strict_types=1);

namespace App\Services\LaserLiga\Outbox;

use App\Game\Application\UnifiedGamesSwitch;
use App\Services\FeatureConfig;
use App\Services\GameSaver;
use Dibi\Exception;
use Lsr\Core\Config;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The durable queue of what LAC has to send to LaserLiga (LAC-16), on the side of those who make changes. Switched on
 * with the environment variable `LIGA_OUTBOX`; off, LAC sends directly as before and nothing is written here.
 *
 * Writing a row is part of the change: call it inside the transaction that makes the change; games are saved through
 * {@see GameSaver}, which makes it one. {@see OutboxDelivery}
 * sends the rows. The payload is built at delivery, from the data as it is then.
 */
class LaserLigaOutbox
{
    private const int UNWRAPPED_SAVE_DELAY_SECONDS = 60;

    public function __construct(
        private readonly Config             $config,
        private readonly FeatureConfig      $features,
        private readonly OutboxRepository   $repository,
        private readonly ClockInterface     $clock,
        private readonly LoggerInterface    $logger,
        private readonly UnifiedGamesSwitch $unified,
    ) {
    }

    public function isEnabled(): bool {
        return filter_var($this->config->getConfig('ENV')['LIGA_OUTBOX'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && $this->features->isFeatureEnabled('liga');
    }

    /**
     * Queue a game that is being saved. With the unified game tables, call it in the transaction that saves the game.
     *
     * @throws Exception
     */
    public function enqueueGame(string $code): void {
        $from = $this->clock->now();
        // Only a legacy save can commit a game in parts, outside GameSaver
        if ( ! $this->unified->enabled && ! GameSaver::isSaving()) {
            // The save commits the game before its players: hold the row back until the save has surely ended.
            $this->logger->error(
                'LaserLiga outbox: a game is saved without GameSaver, its delivery is delayed.',
                ['game' => $code, 'caller' => self::caller()],
            );
            $from = $from->modify('+' . self::UNWRAPPED_SAVE_DELAY_SECONDS . ' seconds');
        }
        $this->repository->enqueue(OutboxKind::GAME, $code, $from);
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

    /** The first place outside the game models and the outbox that led to this save. */
    private static function caller(): string {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $file = $frame['file'] ?? '';
            if ($file !== '' && ! str_contains($file, '/GameModels/') && ! str_contains($file, '/Outbox/') && ! str_contains($file, '/vendor/')) {
                return $file . ':' . ($frame['line'] ?? 0);
            }
        }

        return 'unknown';
    }
}
