<?php

declare(strict_types=1);

namespace App\Services\LaserLiga\Outbox;

use DateTimeInterface;

/**
 * What still waits for delivery to LaserLiga.
 */
final readonly class OutboxStatus
{
    public function __construct(
        public int                $pending,
        /** Of the pending ones, those that failed at least once */
        public int                $failing,
        public ?DateTimeInterface $oldest,
    ) {
    }
}
