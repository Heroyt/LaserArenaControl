<?php

declare(strict_types=1);

namespace App\Core\Workers;

use App\Core\Info;
use App\Http\Controllers\Health;
use App\Services\FontAwesomeManager;
use App\Services\HealthCheck;
use Lsr\Interfaces\RequestInterface;
use Lsr\Roadrunner\ErrorHandlers\HttpErrorHandler;
use ReflectionProperty;
use Spiral\RoadRunner\Http\PSR7Worker;

class HttpWorker extends \Lsr\Roadrunner\Workers\HttpWorker
{
    public function __construct(
        HttpErrorHandler                    $error500Handler,
        HttpErrorHandler                    $error404Handler,
        HttpErrorHandler                    $error403Handler,
        private readonly FontAwesomeManager $fontAwesome,
        private readonly HealthCheck        $healthCheck,
    ) {
        parent::__construct($error500Handler, $error404Handler, $error403Handler);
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
     *
     * The parent keeps its PSR-7 worker private and has no hook for routes that skip the session, hence the reflection.
     * Make `psr7` protected in lsr/roadrunner to drop it.
     */
    private function respondHealth(): void {
        $psr7 = new ReflectionProperty(\Lsr\Roadrunner\Workers\HttpWorker::class, 'psr7')->getValue($this);
        assert($psr7 instanceof PSR7Worker);
        $psr7->respond(Health::toResponse($this->healthCheck->run()));
    }
}
