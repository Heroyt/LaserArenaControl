<?php

declare(strict_types=1);

/**
 * @file  config/services.php
 * @brief List of all DI container definition files
 */

$services = [
    ROOT . 'vendor/lsr/routing/services.neon',
    ROOT . 'vendor/lsr/logging/services.neon',
    ROOT . 'vendor/lsr/serializer/services.neon',
    //    ROOT . 'vendor/lsr/core/services.neon',
    ROOT . 'config/constants.php',
];
$services[] = PRODUCTION ? ROOT . 'config/services.neon' : ROOT . 'config/servicesDebug.neon';
$services[] = ROOT . 'config/tables.neon';
$services[] = ROOT . 'config/competition.neon';

if (file_exists(ROOT . 'private/config.neon')) {
    $services[] = ROOT . 'private/config.neon';
}

return $services;
