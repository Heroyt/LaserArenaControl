<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\App;
use App\Core\Workers\HttpWorker;
use Lsr\Core\Requests\RequestFactory;
use Lsr\Interfaces\RequestInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use Spiral\RoadRunner\Http\PSR7Worker;

/**
 * Sends requests to the application's HTTP worker without a RoadRunner server.
 */
trait DrivesHttpWorker
{
    /**
     * @param list<ResponseInterface> $responses Filled with what the worker answers
     */
    private function httpWorker(array &$responses, LoggerInterface $logger): HttpWorker {
        $worker = App::getService('roadrunner.worker.http');
        self::assertInstanceOf(HttpWorker::class, $worker);
        $psr7 = $this->createStub(PSR7Worker::class);
        $psr7->method('respond')->willReturnCallback(static function (ResponseInterface $response) use (&$responses): void {
            $responses[] = $response;
        });
        new ReflectionProperty(\Lsr\Roadrunner\Workers\HttpWorker::class, 'psr7')->setValue($worker, $psr7);
        $worker->setLogger($logger);
        return $worker;
    }

    /**
     * @param array<string, mixed>|null $body    Sent as JSON, as a script of the page does
     */
    private function workerRequest(string $method, string $path, ?array $body = null): RequestInterface {
        $factory = new Psr17Factory();
        $request = $factory->createServerRequest($method, 'https://localhost' . $path);
        if ($body !== null) {
            $request = $request
                ->withHeader('X-Requested-With', 'XMLHttpRequest')
                ->withHeader('Accept', 'application/json')
                ->withHeader('Content-Type', 'application/json')
                ->withBody($factory->createStream((string) json_encode($body)));
        }
        $requestFactory = App::getServiceByType(RequestFactory::class);
        self::assertInstanceOf(RequestFactory::class, $requestFactory);
        return $requestFactory->fromPsrRequest($request);
    }
}
