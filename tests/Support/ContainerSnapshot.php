<?php

declare(strict_types=1);

namespace Tests\Support;

use Nette\DI\Compiler;
use Nette\DI\Container;
use Nette\DI\ContainerLoader;
use Nette\DI\Extensions\ExtensionsExtension;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Symfony\Component\Console\Command\LazyCommand;

/**
 * Compiles the application's DI configuration into a throw-away container and flattens it into comparable data:
 * the service names, their types, tags and autowiring, and the parameters.
 *
 * The configuration is the list `config/services.php` returns, without the machine-local `private/config.neon`,
 * so the result depends on the repository (and on the environment variables the caller sets) only.
 */
final class ContainerSnapshot
{
    /**
     * @param  list<string>  $configs  Config files in load order
     */
    public static function compile(array $configs): Container {
        $directory = sys_get_temp_dir() . '/lac-di-' . bin2hex(random_bytes(6));
        mkdir($directory, 0777, true);

        $loader = new ContainerLoader($directory, true);
        /** @var class-string<Container> $class */
        $class = $loader->load(
            static function (Compiler $compiler) use ($configs): null {
                $compiler->addExtension('extensions', new ExtensionsExtension());
                foreach ($configs as $config) {
                    $compiler->loadConfig($config);
                }
                return null;
            },
            bin2hex(random_bytes(6)),
        );

        return new $class();
    }

    /**
     * The config files of the application, as the app loads them, minus the machine-local ones.
     *
     * @param  bool  $production  Select the production or the debug variant of the services file
     *
     * @return list<string>
     */
    public static function configFiles(bool $production): array {
        /** @var list<string> $configs */
        $configs = require ROOT . 'config/services.php';

        $result = [];
        foreach ($configs as $config) {
            if (str_ends_with($config, 'private/config.neon')) {
                continue;
            }
            $name = basename($config);
            if (str_starts_with($config, ROOT . 'config/') && ($name === 'services.neon' || $name === 'servicesDebug.neon')) {
                $config = dirname($config) . '/' . ($production ? 'services.neon' : 'servicesDebug.neon');
            }
            $result[] = $config;
        }
        return $result;
    }

    /**
     * @return array{services: array<string, array<string, mixed>>, wiring: array<class-string, array<int, list<string>>>, aliases: array<string, string>, parameters: array<string, mixed>}
     */
    public static function describe(Container $container): array {
        $reflection = new ReflectionClass($container);

        $services = [];
        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED) as $method) {
            if ( ! str_starts_with($method->getName(), 'createService') || $method->getName() === 'createService') {
                continue;
            }
            $name = lcfirst(str_replace('__', '.', substr($method->getName(), strlen('createService'))));
            $type = $method->getReturnType();
            $services[$name] = [
                'type' => $type instanceof ReflectionNamedType ? $type->getName() : (string) $type,
                'tags' => [],
            ];
        }

        // The search extension names the services it finds by their position (01, 02, ...) and the console extension
        // does the same for the lazy command wrappers (console.lazy.01, ...). The positions shift when a search block
        // moves between files: identify those services by their class and by the command name instead.
        $stable = [];
        foreach ($services as $name => $service) {
            if (ctype_digit($name)) {
                $stable[$name] = '#' . $service['type'];
            } elseif (preg_match('/^console\.lazy\.\d+$/', $name) === 1) {
                $command = $container->getService($name);
                assert($command instanceof LazyCommand);
                $stable[$name] = '#console.lazy:' . $command->getName();
            } else {
                $stable[$name] = $name;
            }
        }
        $rename = static fn (string $name): string => $stable[$name] ?? $name;

        /** @var array<class-string, array<int, list<string>>> $wiring */
        $wiring = self::property($reflection, $container, 'wiring');
        foreach ($wiring as $type => $byPriority) {
            foreach ($byPriority as $priority => $names) {
                $names = array_map($rename, $names);
                sort($names);
                $wiring[$type][$priority] = $names;
            }
            ksort($wiring[$type]);
        }
        ksort($wiring);

        /** @var array<string, array<string, mixed>> $tags */
        $tags = self::property($reflection, $container, 'tags');
        foreach ($tags as $tag => $tagged) {
            foreach ($tagged as $name => $value) {
                $services[$name]['tags'][$tag] = $value;
            }
        }

        /** @var array<string, string> $aliases */
        $aliases = array_map($rename, self::property($reflection, $container, 'aliases'));
        ksort($aliases);

        $renamed = [];
        foreach ($services as $name => $service) {
            ksort($service['tags']);
            $renamed[$stable[$name]] = $service;
        }
        ksort($renamed);
        $services = $renamed;

        $parameters = $container->getParameters();
        // Whether the app runs in debug mode comes from the machine's private/config.ini
        unset($parameters['constants']['debug']);

        return [
            'services'   => $services,
            'wiring'     => $wiring,
            'aliases'    => $aliases,
            'parameters' => self::normalise($parameters),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $values
     *
     * @return array<array-key, mixed>
     */
    private static function normalise(array $values): array {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = self::normalise($value);
            } elseif (is_string($value)) {
                $values[$key] = str_replace(ROOT, '{ROOT}/', $value);
            }
        }
        // Lists keep their order; maps are sorted so that the order of the config files does not matter.
        if ( ! array_is_list($values)) {
            ksort($values);
        }
        return $values;
    }

    /**
     * @param  ReflectionClass<Container>  $reflection
     */
    private static function property(ReflectionClass $reflection, Container $container, string $name): mixed {
        return $reflection->getProperty($name)->getValue($container);
    }
}
