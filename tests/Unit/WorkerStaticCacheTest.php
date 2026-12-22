<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Workers\HttpWorker;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\PlayerTrophy;
use App\GameModels\Game\PrintStyle;
use App\GameModels\StaticCache;
use App\Services\FontAwesomeManager;
use App\Services\Health\HealthProbe;
use App\Services\HealthCheck;
use Lsr\Core\App;
use Lsr\Interfaces\RequestFactoryInterface;
use Lsr\Interfaces\RequestInterface;
use Lsr\Roadrunner\ErrorHandlers\HttpErrorHandler;
use Nyholm\Psr7\Factory\Psr17Factory;
use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Spiral\RoadRunner\Http\PSR7Worker;

/**
 * PHP-FPM starts every request with empty statics, a RoadRunner worker does not: what the game models cache in static
 * properties during one request must be gone when the next one starts.
 */
final class WorkerStaticCacheTest extends TestCase
{
    private int $obLevel = 0;

    protected function setUp(): void {
        $this->obLevel = ob_get_level();
        $this->clearModelStatics();
    }

    protected function tearDown(): void {
        // Creating the RoadRunner worker starts an output buffer, which the worker loop never ends.
        while (ob_get_level() > $this->obLevel) {
            ob_end_clean();
        }
        $this->clearModelStatics();
    }

    #[Test]
    public function a_static_filled_by_one_request_is_empty_in_the_next(): void {
        $probe = new class implements HealthProbe {
            /** @var list<array<string, bool>> What the request found when it started */
            public array $seen = [];

            #[Override]
            public function name(): string {
                return 'statics';
            }

            #[Override]
            public function check(): void {
                $this->seen[] = [
                    'trophies'   => PlayerTrophy::$fields !== [],
                    'style'      => PrintStyle::$gotVars,
                    'modeClasses' => self::modeClasses() !== [],
                ];
                // The request fills the statics of the models, one of them private.
                PlayerTrophy::$fields['cs'] = ['score' => ['name' => 'x', 'description' => 'x', 'icon' => 'x']];
                PrintStyle::$gotVars = true;
                new ReflectionProperty(GameModeFactory::class, 'gameModeClasses')
                    ->setValue(null, ['EVO5_TEAM' => 'Some\\Class']);
            }

            /** @return array<string, string> */
            private static function modeClasses(): array {
                return new ReflectionProperty(GameModeFactory::class, 'gameModeClasses')->getValue();
            }
        };
        $worker = $this->worker($probe);

        $worker->handleRequest($this->request('/health'));
        self::assertSame([], PlayerTrophy::$fields, 'The worker does not clear the models after a request.');
        self::assertFalse(PrintStyle::$gotVars);

        $worker->handleRequest($this->request('/health'));

        self::assertCount(2, $probe->seen);
        self::assertSame(['trophies' => false, 'style' => false, 'modeClasses' => false], $probe->seen[0]);
        self::assertSame(['trophies' => false, 'style' => false, 'modeClasses' => false], $probe->seen[1]);
    }

    #[Test]
    public function a_static_left_behind_outside_a_request_does_not_reach_the_next_request(): void {
        $probe = new class implements HealthProbe {
            public bool $sawTrophies = true;

            #[Override]
            public function name(): string {
                return 'statics';
            }

            #[Override]
            public function check(): void {
                $this->sawTrophies = PlayerTrophy::$fields !== [];
            }
        };
        $worker = $this->worker($probe);
        PlayerTrophy::$fields['cs'] = ['score' => ['name' => 'x', 'description' => 'x', 'icon' => 'x']];

        $worker->handleRequest($this->request('/health'));

        self::assertFalse($probe->sawTrophies);
    }

    private function clearModelStatics(): void {
        StaticCache::clear();
    }

    private function worker(HealthProbe $probe): HttpWorker {
        $handler = $this->createStub(HttpErrorHandler::class);
        $worker = new HttpWorker(
            $handler,
            $handler,
            $handler,
            $handler,
            $this->createStub(FontAwesomeManager::class),
            new HealthCheck([$probe]),
        );
        $worker->app = $this->createStub(App::class);
        new ReflectionProperty(\Lsr\Roadrunner\Workers\HttpWorker::class, 'psr7')
            ->setValue($worker, $this->createStub(PSR7Worker::class));
        return $worker;
    }

    private function request(string $path): RequestInterface {
        $factory = \App\Core\App::getContainer()->getByType(RequestFactoryInterface::class);
        $request = $factory->fromPsrRequest(new Psr17Factory()->createServerRequest('GET', 'http://localhost' . $path));
        self::assertInstanceOf(RequestInterface::class, $request);
        return $request;
    }
}
