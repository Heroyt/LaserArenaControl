<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Agent\Live\LiveEventPublisher;
use App\Agent\Live\LiveUpdate;

/**
 * Delivers an update to the listeners of the same PHP process, synchronously. It reaches no other worker and no
 * browser: what tests listen to instead of the Mercure publisher.
 * Nothing is kept: with no listener an update is dropped, so it cannot grow.
 */
class InProcessLiveEventPublisher implements LiveEventPublisher
{
    /** @var list<callable(LiveUpdate): void> */
    private array $listeners = [];

    /**
     * @param callable(LiveUpdate): void $listener
     */
    public function listen(callable $listener): void {
        $this->listeners[] = $listener;
    }

    public function publish(LiveUpdate $update): void {
        foreach ($this->listeners as $listener) {
            $listener($update);
        }
    }
}
