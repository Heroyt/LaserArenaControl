<?php

declare(strict_types=1);

namespace App\Game\Application\Query;

/**
 * What a list of games is ordered by. Equal values keep the order of the ids, in the same direction.
 */
enum GameSort: string
{
    case Start = 'start';
    /** A game that has not ended comes first in ascending order */
    case End  = 'end';
    case Code = 'code';
    case Id   = 'id';
}
