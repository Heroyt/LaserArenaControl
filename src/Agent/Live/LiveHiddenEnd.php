<?php

declare(strict_types=1);

namespace App\Agent\Live;

/**
 * How much of the end of a game the public does not see live.
 */
interface LiveHiddenEnd
{
    /**
     * @return int Whole minutes before the end of a game; 0 hides nothing
     */
    public function minutes(): int;
}
