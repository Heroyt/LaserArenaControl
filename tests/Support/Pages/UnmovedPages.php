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
        // Results page and print
        'game-results/page-latest',
        'game-results/page-listed',
        'game-results/page-older',
        'game-results/page-no-mode',
        'game-results/print-evo5-team-default',
        'game-results/print-evo5-team-graphical',
        'game-results/print-evo5-bases-default',
        'game-results/print-evo5-bases-graphical',
        'game-results/print-evo5-solo-default',
        'game-results/print-evo5-solo-graphical',
        'game-results/print-evo5-one-team-default',
        'game-results/print-evo5-one-team-graphical',
        'game-results/print-evo5-no-mode-default',
        'game-results/print-evo5-no-mode-graphical',
        'game-results/print-evo6-team-default',
        'game-results/print-evo6-team-graphical',
        'game-results/print-evo6-solo-default',
        'game-results/print-evo6-solo-graphical',
        'game-results/print-evo6-no-team-default',
        'game-results/print-evo6-no-team-graphical',
        'game-results/print-evo6-survival-default',
        'game-results/print-evo6-survival-graphical',
        'game-results/print-evo5-oldest-default',
        'game-results/print-evo5-oldest-graphical',
        'game-results/print-cs_CZ-default',
        'game-results/print-cs_CZ-graphical',
        'game-results/print-en_US-default',
        'game-results/print-en_US-graphical',
        'game-results/print-de_DE-default',
        'game-results/print-de_DE-graphical',
        'game-results/print-fr_FR-default',
        'game-results/print-fr_FR-graphical',
        'game-results/print-sk_SK-default',
        'game-results/print-sk_SK-graphical',
        'game-results/print-es_ES-default',
        'game-results/print-es_ES-graphical',
        'game-results/print-uk_UA-default',
        'game-results/print-uk_UA-graphical',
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
