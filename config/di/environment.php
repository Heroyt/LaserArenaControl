<?php

declare(strict_types=1);

/**
 * @file  config/di/environment.php
 * @brief Environment variables that override the DI parameters defined in the neon files (only the ones that are set)
 *
 * The variables and the parameters they replace are listed in {@see EnvironmentParameters::MAP}.
 */

use App\Core\Di\EnvironmentParameters;
use App\Core\Telemetry\Telemetry;

$env = static function (string $name): ?string {
    $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
    return is_string($value) ? $value : null;
};
$parameters = EnvironmentParameters::collect($env);
if (Telemetry::isEnabled($env)) {
    // A branch, not a value: the variables of OpenTelemetry switch the export (config/di/extensions/otel.neon)
    $parameters['telemetry']['enabled'] = true;
}

return ['parameters' => $parameters];
