<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\App;
use Lsr\Core\Routing\Route;
use Lsr\Core\Routing\RouteParameter;
use Lsr\Core\Routing\Router;
use Lsr\Interfaces\RouteInterface;

/**
 * Flattens the application's route table into sorted, comparable text lines
 * (method, path, handler, middleware, name), independent of the router's internal tree.
 */
final class RouteTable
{
    /**
     * @return list<string>
     */
    public static function lines(): array {
        $router = App::getService('routing');
        assert($router instanceof Router);

        $router->unregisterAll();
        $router->loadRoutes();

        $routes = [];
        self::collect($router->getAvailableRoutes(), $routes);

        $lines = [];
        foreach ($routes as $route) {
            $lines[] = self::describe($route);
        }
        sort($lines);
        return array_values(array_unique($lines));
    }

    /**
     * @param array<array-key, mixed> $node
     * @param list<RouteInterface> $routes
     */
    private static function collect(array $node, array &$routes): void {
        foreach ($node as $child) {
            if ($child instanceof RouteInterface) {
                $routes[] = $child;
            } elseif ($child instanceof RouteParameter) {
                self::collect($child->routes, $routes);
            } elseif (is_array($child)) {
                self::collect($child, $routes);
            }
        }
    }

    private static function describe(RouteInterface $route): string {
        $path = '/' . implode('/', array_filter($route->getPath(), static fn ($key) => is_int($key), ARRAY_FILTER_USE_KEY));
        $handler = $route->getHandler();
        if (is_array($handler)) {
            $handler = (is_object($handler[0]) ? $handler[0]::class : $handler[0]) . '::' . $handler[1];
        } elseif (is_string($handler)) {
            $handler = $handler;
        } else {
            $handler = 'closure';
        }

        $middleware = [];
        if ($route instanceof Route) {
            foreach ($route->getMiddleware() as $item) {
                $middleware[] = $item::class;
            }
        }

        return sprintf(
            '%-7s %s -> %s [%s] name=%s',
            $route->getMethod()->value,
            $path,
            $handler,
            implode(',', $middleware),
            $route->getName(),
        );
    }
}
