<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\App;
use Lsr\Core\Requests\RequestFactory;
use Lsr\Orm\ModelRepository;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Sends a request through the real application (router, middleware, controller, DI, database) without a web server.
 *
 * It does what the RoadRunner HTTP worker does for one request: build the request, hand it to the app, run it.
 * Needs the database and Redis (`LAC_TEST_DB=1`, see `tests/Fixtures/PreparedGames/README.md`).
 */
final class InProcessClient
{
    /**
     * @param string $method HTTP method
     * @param string $path Path with the query string, e.g. `/prepared?all=1`
     * @param string|null $jsonBody Raw request body, sent as `application/json`
     * @param array<string,string|null> $headers Added to the headers of the FUNSPACE backend's HTTP client; `null`
     *                                           removes a header, e.g. `X-Requested-With` to ask for a full page
     */
    public static function send(
        string  $method,
        string  $path,
        ?string $jsonBody = null,
        array   $headers = [],
    ): ResponseInterface {
        $factory = new Psr17Factory();
        // The headers the FUNSPACE backend's httpx client sends with every call.
        $request = $factory->createServerRequest($method, 'https://localhost' . $path)
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withHeader('Accept', 'application/json');
        if ($jsonBody !== null) {
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody($factory->createStream($jsonBody));
        }
        foreach ($headers as $name => $value) {
            $request = $value === null ? $request->withoutHeader($name) : $request->withHeader($name, $value);
        }

        $requestFactory = App::getServiceByType(RequestFactory::class);
        if ( ! $requestFactory instanceof RequestFactory) {
            throw new RuntimeException('The request factory is not registered in the DI container.');
        }

        // As the HTTP worker does between requests.
        ModelRepository::clearInstances();

        $app = App::getInstance();
        $app->setRequest($requestFactory->fromPsrRequest($request));
        if ( ! $app->session->isInitialized()) {
            $app->session->init();
        }

        return $app->run();
    }
}
