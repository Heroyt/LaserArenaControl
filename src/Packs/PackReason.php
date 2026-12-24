<?php

declare(strict_types=1);

namespace App\Packs;

/**
 * Why a pack needs a look: one sentence, and what to do.
 */
final readonly class PackReason
{
    public const string EMPTY = 'empty';
    public const string LOW = 'low';
    public const string LOST = 'lost';
    public const string DROPOUTS = 'dropouts';

    public function __construct(
        public string       $kind,
        public PackSeverity $severity,
        public string       $text,
        public string       $hint,
    ) {
    }

    /** Charging it (or saying so) answers this reason. */
    public function isBattery(): bool {
        return $this->kind !== self::DROPOUTS;
    }
}
