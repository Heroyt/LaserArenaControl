<?php

declare(strict_types=1);

namespace App\Packs;

final readonly class PackStatus
{
    /**
     * @param list<PackReason> $reasons Worst first
     */
    public function __construct(
        public PackSeverity $severity,
        public array        $reasons = [],
    ) {
    }

    public function hasBatteryReason(): bool {
        return array_any($this->reasons, static fn (PackReason $r): bool => $r->isBattery());
    }
}
