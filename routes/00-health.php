<?php

declare(strict_types=1);

/**
 * @file  00-health.php
 * @brief Liveness check for Docker/Komodo health checks (also answered earlier by the HTTP worker, see HttpWorker)
 */

use App\Http\Controllers\Health;
use Lsr\Core\Routing\Router;

/** @var Router $this */

$this->get('/health', [Health::class, 'check'])->name('health');
