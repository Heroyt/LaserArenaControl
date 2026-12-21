<?php

declare(strict_types=1);

namespace App\Services\Health;

use App\Core\App;
use Lsr\Interfaces\RequestFactoryInterface;
use Lsr\Interfaces\RequestInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Override;
use RuntimeException;

/**
 * A real public page is routed, handled and rendered in-process (the whole stack except the HTTP server).
 *
 * Meant for the smoke test: it is far heavier than the `/health` checks.
 */
final readonly class PageRenderProbe implements SmokeProbe
{
    public const string DEFAULT_PATH = '/public/music';

    /**
     * @param non-empty-string $path
     */
    public function __construct(
        private App                     $app,
        private RequestFactoryInterface $requestFactory,
        private string                  $path = self::DEFAULT_PATH,
    ) {
    }

    #[Override]
    public function name(): string {
        return 'page-render';
    }

    #[Override]
    public function check(): void {
        $psrRequest = new Psr17Factory()
            ->createServerRequest('GET', 'http://localhost' . $this->path)
            ->withHeader('Accept', 'text/html');
        $request = $this->requestFactory->fromPsrRequest($psrRequest);
        if ( ! $request instanceof RequestInterface) {
            throw new RuntimeException('The request factory did not build an application request.');
        }
        $this->app->setRequest($request);
        if ( ! $this->app->session->isInitialized()) {
            $this->app->session->init();
        }

        $response = $this->app->run();
        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException(
                sprintf('GET %s returned HTTP %d.', $this->path, $response->getStatusCode()),
            );
        }
        if ( ! str_contains((string)$response->getBody(), '</html>')) {
            throw new RuntimeException(sprintf('GET %s did not render a complete HTML page.', $this->path));
        }
    }
}
