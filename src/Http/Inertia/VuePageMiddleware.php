<?php

declare(strict_types=1);

namespace App\Http\Inertia;

use Lsr\Core\App;
use Lsr\Core\Requests\Request;
use Lsr\Inertia\Factory\InertiaFactoryInterface;
use Lsr\Inertia\Middleware\InertiaMiddleware;
use Lsr\Inertia\Services\Inertia;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The Inertia middleware of the Vue pages: a visit from a page of an old build is answered 409 before the controller
 * runs. The controller would use up the flash messages for an answer the browser throws away.
 */
final class VuePageMiddleware extends InertiaMiddleware
{
    public function __construct(
        InertiaFactoryInterface $inertiaFactory,
        private readonly App    $app,
    ) {
        parent::__construct($inertiaFactory);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface {
        // The parent gives the request its Inertia instance, and turns the answer to a stale page into the 409.
        return parent::process($request, new class ($handler, $this->app) implements RequestHandlerInterface {
            public function __construct(
                private readonly RequestHandlerInterface $handler,
                private readonly App                     $app,
            ) {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface {
                $inertia = $request->getAttribute(InertiaMiddleware::INERTIA_ATTRIBUTE);
                assert($inertia instanceof Inertia && $request instanceof Request);
                if (
                    $inertia->version === null
                    || $request->getMethod() !== 'GET'
                    || ! $request->hasHeader('X-Inertia')
                    || $request->getHeaderLine('X-Inertia-Version') === $inertia->version
                ) {
                    return $this->handler->handle($request);
                }

                // What a redirect passed to this request is read already: pass it on to the reload that follows.
                $request->passErrors = $request->getErrors();
                $request->passNotices = $request->getNotices();
                return $this->app->redirect($request->getUri(), $request);
            }
        });
    }
}
