<?php

declare(strict_types=1);

/**
 * @file  config/services.php
 * @brief List of all DI container definition files
 *
 * Later files override the earlier ones: the defaults (config/di/services*.neon) are overridden by the environment
 * variables (config/di/environment.php), those by the optional machine-local files.
 */

$services = [
    ROOT . 'vendor/lsr/routing/services.neon',
    ROOT . 'vendor/lsr/logging/services.neon',
    ROOT . 'vendor/lsr/serializer/services.neon',
    //    ROOT . 'vendor/lsr/core/services.neon',
    ROOT . 'config/di/constants.php',
];
$services[] = PRODUCTION ? ROOT . 'config/di/services.neon' : ROOT . 'config/di/servicesDebug.neon';
$services[] = ROOT . 'config/di/environment.php';

if (file_exists(ROOT . 'config/di/services.local.neon')) {
    $services[] = ROOT . 'config/di/services.local.neon';
}

if (file_exists(ROOT . 'private/config.neon')) {
    $services[] = ROOT . 'private/config.neon';
}

return $services;
