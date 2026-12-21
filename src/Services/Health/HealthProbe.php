<?php

declare(strict_types=1);

namespace App\Services\Health;

use Throwable;

/**
 * One thing the application depends on to serve requests (database, cache, ...).
 */
interface HealthProbe
{
    /**
     * @return non-empty-string Stable identifier of the checked part, used as a key in the health report.
     */
    public function name(): string;

    /**
     * Verify that the part works. Must be cheap and must not change any application state.
     *
     * @throws Throwable When the part is not usable.
     */
    public function check(): void;
}
