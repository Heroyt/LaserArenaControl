<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\App;
use App\Http\Controllers\E405;
use Lsr\Core\Requests\Request;
use Lsr\Core\Routing\Exceptions\MethodNotAllowedException;
use Lsr\Interfaces\RequestFactoryInterface;
use Lsr\Roadrunner\ErrorHandlers\HttpErrorHandler;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Golden\GoldenFixtures;

/**
 * A wrong HTTP method is answered with LAC's own error page (like 403 and 404), not the library's plain default.
 */
final class MethodNotAllowedPageTest extends TestCase
{
    protected function setUp(): void {
        parent::setUp();
        GoldenFixtures::useApplicationContainer();
    }

    #[Test]
    public function the_worker_uses_the_lac_405_handler(): void {
        self::assertInstanceOf(E405::class, App::getService('roadrunner.httpErrorHandler.405'));
    }

    #[Test]
    public function an_api_client_gets_a_json_405(): void {
        $response = $this->handler()->showError($this->request('application/json'), new MethodNotAllowedException());

        self::assertSame(405, $response->getStatusCode());
        self::assertStringContainsString('application/json', $response->getHeaderLine('Content-Type'));
    }

    private function handler(): HttpErrorHandler {
        $handler = App::getService('roadrunner.httpErrorHandler.405');
        self::assertInstanceOf(HttpErrorHandler::class, $handler);
        return $handler;
    }

    private function request(string $accept): Request {
        $factory = App::getContainer()->getByType(RequestFactoryInterface::class);
        $request = $factory->fromPsrRequest(
            new Psr17Factory()->createServerRequest('POST', 'https://localhost/results')->withHeader('Accept', $accept),
        );
        self::assertInstanceOf(Request::class, $request);
        App::getInstance()->setRequest($request);
        return $request;
    }
}
