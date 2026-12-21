<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Workers\HttpWorker;
use App\Services\FontAwesomeManager;
use App\Services\HealthCheck;
use Lsr\Core\App;
use Lsr\Interfaces\RequestFactoryInterface;
use Lsr\Interfaces\RequestInterface;
use Lsr\Roadrunner\ErrorHandlers\HttpErrorHandler;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use ReflectionProperty;
use Spiral\RoadRunner\Http\PSR7Worker;
use Tests\Support\FakeProbe;

/**
 * `/health` is polled constantly and must not start a session (a Redis record per poll).
 */
final class HealthWorkerTest extends TestCase
{
    /** @var list<ResponseInterface> */
    private array $responses = [];
    private int $obLevel = 0;

    protected function setUp(): void {
        $this->obLevel = ob_get_level();
    }

    protected function tearDown(): void {
        // Creating the RoadRunner worker starts an output buffer, which the worker loop never ends.
        while (ob_get_level() > $this->obLevel) {
            ob_end_clean();
        }
    }

    #[Test]
    public function health_is_answered_without_touching_the_session(): void {
        $worker = $this->worker(new FakeProbe('database'), new FakeProbe('redis'));

        $worker->handleRequest($this->request('GET', '/health'));

        self::assertCount(1, $this->responses);
        self::assertSame(200, $this->responses[0]->getStatusCode());
        self::assertSame('', $this->responses[0]->getHeaderLine('Set-Cookie'));
    }

    #[Test]
    public function a_failing_dependency_is_still_a_503_without_a_session(): void {
        $worker = $this->worker(new FakeProbe('database'), new FakeProbe('redis', false));

        $worker->handleRequest($this->request('GET', '/health'));

        self::assertCount(1, $this->responses);
        self::assertSame(503, $this->responses[0]->getStatusCode());
    }

    private function worker(FakeProbe ...$probes): HttpWorker {
        $handler = $this->createStub(HttpErrorHandler::class);
        $worker = new HttpWorker(
            $handler,
            $handler,
            $handler,
            $handler,
            $this->createStub(FontAwesomeManager::class),
            new HealthCheck(array_values($probes)),
        );

        // Any use of the session on the health path fails: the readonly `session` property of this App is unset.
        $worker->app = $this->createStub(App::class);

        $psr7 = $this->createStub(PSR7Worker::class);
        $psr7->method('respond')->willReturnCallback(function (ResponseInterface $response): void {
            $this->responses[] = $response;
        });
        new ReflectionProperty(\Lsr\Roadrunner\Workers\HttpWorker::class, 'psr7')->setValue($worker, $psr7);

        return $worker;
    }

    private function request(string $method, string $path): RequestInterface {
        $factory = \App\Core\App::getContainer()->getByType(RequestFactoryInterface::class);
        $request = $factory->fromPsrRequest(new Psr17Factory()->createServerRequest($method, 'http://localhost' . $path));
        self::assertInstanceOf(RequestInterface::class, $request);
        return $request;
    }
}
