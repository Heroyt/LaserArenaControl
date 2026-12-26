<?php

declare(strict_types=1);

namespace App\Game\Application;

/**
 * Which game data the application works with: false is the legacy per-system tables and the code that reads and writes
 * them, true the unified tables of lsr/lg-domain (after `games:migrate`). It is the one place the switch is read
 * (`LAC_UNIFIED_GAMES`): inject it where the old and the new code part, at the entry of an action, a screen or a job.
 */
final readonly class UnifiedGamesSwitch
{
    public function __construct(public bool $enabled) {
    }
}
