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
        // Lists, public pages, game API
        'lists/staff-day',
        'lists/public-day',
        'lists/public-game',
        'lists/api-rows',
        'lists/api-expanded',
        // Gate screens
        'gate/timer',
        'gate/live_game',
        'gate/idle.stats',
        'gate/idle.stats_cameras',
        'gate/idle.highlights',
        'gate/idle.highlights_cameras',
        'gate/idle.month.stats',
        'gate/idle.month.top_players',
        'gate/results.hidden',
        'gate/results.lasermaxx.rankable',
        'gate/results.lasermaxx.100naboju',
        'gate/results.lasermaxx.survival',
        'gate/results-evo6',
        'gate/results-tma',
        'gate/results-survival',
        'gate/state-just-finished',
        'gate/state-finished',
        'gate/state-manual',
        // Tournament screens
        'tournament-gate/full-tournament.games',
        'tournament-gate/full-tournament.standings',
        'tournament-gate/full-tournament.players',
    ];
}
