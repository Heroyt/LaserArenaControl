<?php

declare(strict_types=1);

namespace App\Game\Application\Query;

/**
 * The number a regression model predicts; the value is its column in `game_players`.
 */
enum RegressionValue: string
{
    case Hits        = 'hits';
    case Deaths      = 'deaths';
    case HitsOther   = 'hits_other';
    case DeathsOther = 'deaths_other';
    case HitsOwn     = 'hits_own';
    case DeathsOwn   = 'deaths_own';
}
