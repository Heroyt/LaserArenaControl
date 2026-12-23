<?php

declare(strict_types=1);

namespace App\Core\Telemetry;

use Closure;
use Lsr\Scheduler\Lifecycle\SchedulerLifecycleScopeInterface;
use Throwable;

/** See {@see FlushingSchedulerHook} */
final readonly class FlushingSchedulerScope implements SchedulerLifecycleScopeInterface
{
    /**
     * @param  Closure():void  $done
     */
    public function __construct(
        private SchedulerLifecycleScopeInterface $inner,
        private Closure                          $done,
    ) {
    }

    public function recordException(Throwable $exception): void {
        $this->inner->recordException($exception);
    }

    public function complete(?int $exitCode = null): void {
        try {
            $this->inner->complete($exitCode);
        } finally {
            ($this->done)();
        }
    }
}
