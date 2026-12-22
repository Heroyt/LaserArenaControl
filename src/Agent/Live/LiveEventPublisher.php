<?php

declare(strict_types=1);

namespace App\Agent\Live;

/**
 * Publishes live updates to the screens. The Mercure implementation arrives with LAC-23; until then the only
 * implementation is {@see InProcessLiveEventPublisher}, and screens read the stored state (`GET /api/live/{id}`).
 */
interface LiveEventPublisher
{
    public function publish(LiveUpdate $update): void;
}
