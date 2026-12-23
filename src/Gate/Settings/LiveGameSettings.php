<?php

declare(strict_types=1);

namespace App\Gate\Settings;

/**
 * Settings of the live game screen.
 */
readonly class LiveGameSettings extends GateSettings
{
    public const int DEFAULT_HIDDEN_MINUTES = 1;
    public const int MAX_HIDDEN_MINUTES = 60;

    /**
     * @param int $hiddenMinutes The last minutes of a game are kept secret on the screen (0 = never)
     */
    public function __construct(public int $hiddenMinutes = self::DEFAULT_HIDDEN_MINUTES) {
    }
}
