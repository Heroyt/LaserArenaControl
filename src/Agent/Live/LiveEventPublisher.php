<?php

declare(strict_types=1);

namespace App\Agent\Live;

/**
 * Publishes live updates to the screens: {@see MercureLiveEventPublisher}. The stored state (`GET /api/live/{id}`) stays
 * the source of truth, so an update that does not arrive loses nothing.
 */
interface LiveEventPublisher
{
    public function publish(LiveUpdate $update): void;
}
