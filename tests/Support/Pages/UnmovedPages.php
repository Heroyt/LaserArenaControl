<?php

declare(strict_types=1);

namespace Tests\Support\Pages;

/**
 * The recorded pages that cannot pass with the switch to the unified game tables on, because they still read the legacy
 * ones. The second run expects each of them to fail, and fails when one passes: the change that moves a page to the
 * query services (`src/Game/Application/Query`) removes its lines, and at the end this list goes away.
 */
final class UnmovedPages
{
    /** @var list<string> Names as under `tests/Golden/pages/` */
    public const array NAMES = [
        // Tournament screens
        'tournament-gate/full-tournament.games',
        'tournament-gate/full-tournament.standings',
        'tournament-gate/full-tournament.players',
    ];
}
