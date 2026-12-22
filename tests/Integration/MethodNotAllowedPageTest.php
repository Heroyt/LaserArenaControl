<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use Lsr\Core\Requests\Request;
use Lsr\Core\Routing\Exceptions\MethodNotAllowedException;
use Lsr\Interfaces\RequestFactoryInterface;
use Lsr\Roadrunner\ErrorHandlers\HttpErrorHandler;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The 405 page uses the LAC layout (its menu reads the database), so it runs with the integration suite.
 */
final class MethodNotAllowedPageTest extends TestCase
{
    private ?string $createdThemeFile = null;

    protected function setUp(): void {
        // The layout links the generated theme stylesheet (`bin/console theme:generate`).
        $theme = ROOT . 'dist/theme.css';
        if ( ! file_exists($theme) && (is_dir(ROOT . 'dist') || mkdir(ROOT . 'dist', 0777, true))) {
            touch($theme);
            $this->createdThemeFile = $theme;
        }
    }

    protected function tearDown(): void {
        if ($this->createdThemeFile !== null) {
            unlink($this->createdThemeFile);
        }
    }

    #[Test]
    public function a_browser_gets_the_styled_405_page(): void {
        $handler = App::getService('roadrunner.httpErrorHandler.405');
        self::assertInstanceOf(HttpErrorHandler::class, $handler);
        $factory = App::getContainer()->getByType(RequestFactoryInterface::class);
        $request = $factory->fromPsrRequest(
            new Psr17Factory()->createServerRequest('POST', 'https://localhost/results')->withHeader('Accept', 'text/html'),
        );
        self::assertInstanceOf(Request::class, $request);
        App::getInstance()->setRequest($request);

        $response = $handler->showError($request, new MethodNotAllowedException());

        self::assertSame(405, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringContainsString('<h1>405</h1>', $body);
        self::assertStringContainsString('<html', $body);
    }
}
