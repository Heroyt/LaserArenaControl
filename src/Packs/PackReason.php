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
    /** Lost results again and again with a good battery: not the battery. */
    public const string REPEATED = 'repeated';
    /** The console has not heard from it since its last game. */
    public const string SILENT = 'silent';
    /** The staff marked it as broken. */
    public const string MANUAL = 'manual';

    public function __construct(
        public string       $kind,
        public PackSeverity $severity,
        public string       $text,
        public string       $hint,
    ) {
    }

    /** Charging it (or saying so) answers this reason. */
    public function isBattery(): bool {
        return ! in_array($this->kind, [self::DROPOUTS, self::REPEATED, self::MANUAL], true);
    }
}
