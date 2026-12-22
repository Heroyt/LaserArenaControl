<?php

declare(strict_types=1);

/**
 * @file  config/di/environment.php
 * @brief Environment variables that override the DI parameters defined in the neon files (only the ones that are set)
 *
 * The variables and the parameters they replace are listed in {@see EnvironmentParameters::MAP}.
 */

use App\Core\Di\EnvironmentParameters;

return [
    'parameters' => EnvironmentParameters::collect(
        static function (string $name): ?string {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
            return is_string($value) ? $value : null;
        },
    ),
];
