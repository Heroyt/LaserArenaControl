<?php

declare(strict_types=1);

namespace App\Game\Application\Query;

/**
 * A number of a player that players are compared by; the value is its column in `game_players`.
 */
enum PlayerValue: string
{
    case Score    = 'score';
    case Skill    = 'skill';
    case Hits     = 'hits';
    case Deaths   = 'deaths';
    case Accuracy = 'accuracy';
    case Shots    = 'shots';
    case HitsOwn  = 'hits_own';
}
