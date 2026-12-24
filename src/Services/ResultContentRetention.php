<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;

/**
 * How long the stored content of an upload is kept. It holds player names, so it goes some days after the last attempt
 * to import it, also when the import never succeeded; until then `games:import <file name>` can import it by hand.
 *
 * The time of the last removal lives in the scheduler process: after a restart it removes at its first run.
 */
class ResultContentRetention
{
    private ?int $removedAt = null;

    public function __construct(
        private readonly ResultFileImportStateRepository $stateRepository,
        private readonly int                             $days = 14,
        private readonly int                             $intervalSeconds = 3600,
    ) {
    }

    /**
     * Remove what is too old, at most once in the interval.
     *
     * @return int Rows whose content was removed
     */
    public function removeExpired(DateTimeImmutable $now): int {
        if ($this->removedAt !== null && $now->getTimestamp() - $this->removedAt < $this->intervalSeconds) {
            return 0;
        }
        $this->removedAt = $now->getTimestamp();

        return $this->stateRepository->removeContent($now->modify('-' . $this->days . ' days'));
    }
}
