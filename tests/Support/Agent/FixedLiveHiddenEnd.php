<?php

declare(strict_types=1);

namespace Tests\Support\Agent;

use App\Agent\Live\LiveHiddenEnd;

final readonly class FixedLiveHiddenEnd implements LiveHiddenEnd
{
    public function __construct(private int $minutes) {
    }

    public function minutes(): int {
        return $this->minutes;
    }
}
