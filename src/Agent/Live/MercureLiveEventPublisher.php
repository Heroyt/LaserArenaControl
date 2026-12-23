<?php

declare(strict_types=1);

namespace App\Agent\Live;

use App\Services\Mercure\MercureHub;

/**
 * Sends the live updates to the screens through the Mercure hub, one topic per system.
 */
final readonly class MercureLiveEventPublisher implements LiveEventPublisher
{
    public function __construct(private MercureHub $hub) {
    }

    public function publish(LiveUpdate $update): void {
        $this->hub->publish($update->topic(), $update->envelope());
    }
}
