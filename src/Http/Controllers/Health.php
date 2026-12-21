<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Health\HealthReport;
use App\Services\HealthCheck;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * Liveness of the dependencies for Docker/Komodo health checks. Public and unauthenticated, so the body names only
 * the checked parts and never the reason of a failure.
 */
class Health extends Controller
{
    public const string PATH = '/health';

    public function __construct(private readonly HealthCheck $healthCheck) {
    }

    public function check(): ResponseInterface {
        return self::toResponse($this->healthCheck->run());
    }

    public static function toResponse(HealthReport $report): ResponseInterface {
        return new Response(
            new \Nyholm\Psr7\Response(
                $report->isHealthy() ? 200 : 503,
                ['Cache-Control' => 'no-store'],
            ),
        )->withJsonBody($report->toPublicArray());
    }
}
