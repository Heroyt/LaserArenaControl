<?php

declare(strict_types=1);

namespace App\Services\Health;

/**
 * A probe too heavy for the `/health` endpoint, run only by the `app:smoke-test` command.
 */
interface SmokeProbe extends HealthProbe
{
}
