<?php

declare(strict_types=1);

namespace App\Core\Workers;

use App\Core\Info;
use App\Http\Controllers\Health;
use App\Services\FontAwesomeManager;
use App\Services\HealthCheck;
use Lsr\Interfaces\RequestInterface;
use Lsr\Roadrunner\ErrorHandlers\HttpErrorHandler;

class HttpWorker extends \Lsr\Roadrunner\Workers\HttpWorker
{
    public function __construct(
        HttpErrorHandler                    $error500Handler,
        HttpErrorHandler                    $error403Handler,
        HttpErrorHandler                    $error404Handler,
        HttpErrorHandler                    $error405Handler,
        private readonly FontAwesomeManager $fontAwesome,
        private readonly HealthCheck        $healthCheck,
    ) {
        parent::__construct($error500Handler, $error403Handler, $error404Handler, $error405Handler);
    }

    public function handleRequest(RequestInterface $request): void {
        if ($request->getMethod() === 'GET' && $request->getUri()->getPath() === Health::PATH) {
            $this->respondHealth();
            return;
        }
        Info::clearStaticCache();
        parent::handleRequest($request);
        $this->fontAwesome->saveIcons();
    }

    /**
     * `/health` is polled every few seconds, so it is answered before the session is started: the parent would
     * create (and, on close, store in Redis) a session for every poll.
     */
    private function respondHealth(): void {
        $this->respond(Health::toResponse($this->healthCheck->run()));
    }
}
