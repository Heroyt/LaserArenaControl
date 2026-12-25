<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\Inertia\VersionedInertiaFactory;
use App\Http\Inertia\ViteBuild;
use App\Http\Inertia\VuePageController;
use App\Http\Inertia\VuePageMiddleware;
use Lsr\Core\App;
use Lsr\Core\Menu\MenuBuilder;
use Lsr\Core\PreviousRequestState;
use Lsr\Core\Requests\Request;
use Lsr\Inertia\Factory\InertiaFactoryInterface;
use Nette\Assets\Registry;
use Nette\Assets\ViteMapper;
use Nette\Utils\FileSystem;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Redis;

/**
 * What the session holds for a Vue page (flash messages, what a redirect passed) reaches the browser, also when the
 * answer is a reload or a part of the page.
 */
final class VuePageMessagesTest extends TestCase
{
    private string $build;
    private VersionedInertiaFactory $factory;
    private bool $stubbedRedis = false;

    protected function setUp(): void {
        parent::setUp();
        // The session of the application is kept in Redis; unit tests have none.
        $container = App::getContainer();
        if ( ! $container->isCreated('redis')) {
            $container->addService('redis', $this->createStub(Redis::class));
            $this->stubbedRedis = true;
        }
        // The menu reads gate types from the database.
        $container->removeService('menu.builder');
        $container->addService('menu.builder', $this->createStub(MenuBuilder::class));
        App::getInstance()->session->getFlashMessages();

        $this->build = sys_get_temp_dir() . '/lac-vite-' . bin2hex(random_bytes(6));
        FileSystem::write(
            $this->build . '/.vite/manifest.json',
            '{"assets/js/app.ts":{"file":"app.js","isEntry":true}}',
        );
        $registry = new Registry();
        $registry->addMapper('default', new ViteMapper('/dist/vite', $this->build));
        $inertia = App::getService('inertia.factory');
        assert($inertia instanceof InertiaFactoryInterface);
        $this->factory = new VersionedInertiaFactory($inertia, new ViteBuild($registry));
    }

    protected function tearDown(): void {
        App::getContainer()->removeService('menu.builder');
        App::getInstance()->session->getFlashMessages();
        if ($this->stubbedRedis) {
            App::getContainer()->removeService('redis');
        }
        FileSystem::delete($this->build);
        parent::tearDown();
    }

    #[Test]
    public function a_page_of_an_old_build_is_reloaded_without_using_up_the_flash_messages(): void {
        App::getInstance()->session->flashSuccess('Saved');

        $response = $this->visit(['X-Inertia-Version' => 'old']);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('http://lac/games', $response->getHeaderLine('X-Inertia-Location'));
        self::assertSame(
            ['Saved'],
            array_column(App::getInstance()->session->getFlashMessages(), 'message'),
        );
    }

    #[Test]
    public function what_a_redirect_passed_to_a_stale_visit_waits_for_the_reload(): void {
        $request = new Request(new ServerRequest('GET', 'http://lac/games', ['X-Inertia' => 'true']));
        $request->addError('Saving failed');

        $this->middleware()->process($request, $this->handler());

        self::assertSame(
            ['errors' => ['Saving failed'], 'notices' => []],
            App::getInstance()->session->getFlash(PreviousRequestState::FLASH_KEY),
        );
    }

    #[Test]
    public function a_partial_reload_that_does_not_ask_for_the_shell_still_delivers_the_flash_messages(): void {
        App::getInstance()->session->flashSuccess('Saved');

        $response = $this->visit([
            'X-Inertia-Version'           => (string) $this->factory->fromRequest(new ServerRequest('GET', '/'))->version,
            'X-Inertia-Partial-Component' => 'Games',
            'X-Inertia-Partial-Data'      => 'games',
        ]);

        /** @var array{props: array{shell?: array{notices: list<array{content: string}>}, games: list<mixed>}} $page */
        $page = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['Saved'], array_column($page['props']['shell']['notices'] ?? [], 'content'));
    }

    private function middleware(): VuePageMiddleware {
        return new VuePageMiddleware($this->factory, App::getInstance());
    }

    /**
     * An Inertia visit of a Vue page of a controller, through its middleware.
     *
     * @param array<string, string> $headers
     */
    private function visit(array $headers): ResponseInterface {
        return $this->middleware()->process(
            new Request(new ServerRequest('GET', 'http://lac/games', ['X-Inertia' => 'true', ...$headers])),
            $this->handler(),
        );
    }

    /** The controller's part of a request: init(), which reads the flash messages, and the page. */
    private function handler(): RequestHandlerInterface {
        $controller = new class extends VuePageController {
            public function show(): ResponseInterface {
                return $this->vuePage('Games', ['games' => []]);
            }
        };
        App::getContainer()->callInjects($controller);
        $controller->inertiaFactory = $this->factory;

        return new class ($controller) implements RequestHandlerInterface {
            public function __construct(private readonly VuePageController $controller) {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface {
                assert($request instanceof Request && method_exists($this->controller, 'show'));
                $this->controller->init($request);
                return $this->controller->show();
            }
        };
    }
}
