<?php

declare(strict_types=1);

namespace App\Core\Workers;

use App\Core\Info;
use App\Http\Controllers\Health;
use App\Services\FontAwesomeManager;
use App\Services\HealthCheck;
use Lsr\Interfaces\RequestInterface;
use Lsr\Roadrunner\ErrorHandlers\HttpErrorHandler;
use Lsr\Roadrunner\Lifecycle\MemoryGuard;
use Override;
use Psr\Log\LoggerInterface;
use Throwable;

class HttpWorker extends \Lsr\Roadrunner\Workers\HttpWorker
{
    private ?LoggerInterface $workerLogger = null;

    public function __construct(
        HttpErrorHandler                    $error500Handler,
        HttpErrorHandler                    $error403Handler,
        HttpErrorHandler                    $error404Handler,
        HttpErrorHandler                    $error405Handler,
        private readonly FontAwesomeManager $fontAwesome,
        private readonly HealthCheck        $healthCheck,
        private readonly ?MemoryGuard       $memoryGuard = null,
    ) {
        parent::__construct($error500Handler, $error403Handler, $error404Handler, $error405Handler);
    }

    #[Override]
    public function setLogger(LoggerInterface $logger): static {
        $this->workerLogger = $logger;
        return parent::setLogger($logger);
    }

    public function handleRequest(RequestInterface $request): void {
        try {
            if ($request->getMethod() === 'GET' && $request->getUri()->getPath() === Health::PATH) {
                $this->respondHealth();
                return;
            }
            Info::clearStaticCache();
            parent::handleRequest($request);
            $this->fontAwesome->saveIcons();
        } finally {
            $this->logRecycling($request);
        }
    }

    /**
     * `/health` is polled every few seconds, so it is answered before the session is started: the parent would
     * create (and, on close, store in Redis) a session for every poll.
     */
    private function respondHealth(): void {
        $this->respond(Health::toResponse($this->healthCheck->run()));
    }

    /**
     * The iteration guard of the parent recycles the worker after a request that left it over the memory threshold
     * and logs the usage. It does not know the request, so the route that pushed the worker over is logged here.
     */
    private function logRecycling(RequestInterface $request): void {
        try {
            if ($this->memoryGuard === null || ! $this->memoryGuard->isExceeded()) {
                return;
            }
            $logger = $this->workerLogger ?? $this->app->getLogger();
            $logger->warning(
                sprintf(
                    'Worker will be recycled after %s %s: memory usage %d B exceeds %d B (%.0f%% of memory_limit).',
                    $request->getMethod(),
                    $request->getUri()->getPath(),
                    $this->memoryGuard->getUsage(),
                    (int) $this->memoryGuard->threshold,
                    $this->memoryGuard->fraction * 100,
                ),
                [
                    'method'    => $request->getMethod(),
                    'path'      => $request->getUri()->getPath(),
                    'usage'     => $this->memoryGuard->getUsage(),
                    'threshold' => $this->memoryGuard->threshold,
                ],
            );
        } catch (Throwable) {
            // Logging must not affect the worker.
        }
    }
}
