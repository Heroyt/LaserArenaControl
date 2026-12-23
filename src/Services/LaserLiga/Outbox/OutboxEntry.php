<?php

declare(strict_types=1);

namespace App\Services\LaserLiga\Outbox;

/**
 * One row of the outbox, as it was when it was read for delivery.
 */
final readonly class OutboxEntry
{
    public function __construct(
        public int        $id,
        public OutboxKind $kind,
        public string     $entity,
        /** Raised by every new change: a delivery only completes the revision it sent */
        public int        $revision,
        public int        $attempts,
    ) {
    }
}
