<?php

declare(strict_types=1);

namespace App\Packs;

/**
 * The charge levels at which LAC warns: `charge` asks to charge the pack before a game, `empty` (the console's own
 * warning level) says not to hand it out.
 */
final readonly class PackThresholds
{
    /** The arena's experience: a pack that starts a game at 7 often does not finish it. */
    public const int DEFAULT_CHARGE = 7;
    /** The console's usual `battery_warning_level`. */
    public const int DEFAULT_EMPTY = 4;

    public function __construct(
        public int $charge = self::DEFAULT_CHARGE,
        public int $empty = self::DEFAULT_EMPTY,
    ) {
    }
}
