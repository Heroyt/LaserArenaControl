<?php

declare(strict_types=1);

/**
 * @file  config/di/environment.php
 * @brief Environment variables that override the DI parameters defined in the neon files (only the ones that are set)
 *
 * The variables and the parameters they replace are listed in {@see EnvironmentParameters::MAP}. The variables of
 * OpenTelemetry also schedule the job that reports the state of the arena.
 */

use App\Core\Di\EnvironmentParameters;
use App\Core\Telemetry\Telemetry;

$env = static function (string $name): ?string {
    $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
    return is_string($value) ? $value : null;
};
$parameters = EnvironmentParameters::collect($env);
$config = ['parameters' => $parameters];
if (Telemetry::isEnabled($env)) {
    // A branch, not a value: the variables of OpenTelemetry switch the export (config/di/extensions/otel.neon)
    $config['parameters']['telemetry']['enabled'] = true;
    // State worth an alert (agents, imports, outbox, certificate): scheduled only while there is an export
    $config['scheduler']['jobs']['arenaMetrics'] = [
        'every' => '1 minute',
        'task'  => '@cron.arenaMetrics',
        'group' => 'maintenance',
    ];
}

return $config;
