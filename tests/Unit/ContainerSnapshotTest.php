<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Di\EnvironmentParameters;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\ContainerSnapshot;

/**
 * Pins what the DI configuration offers (service names, types, tags, autowiring, aliases) and the default parameter
 * values, so that splitting or moving the config files cannot silently add, drop or change a service or a parameter.
 * It also covers the environment variables that override the parameters.
 *
 * The container is compiled from the files under config/ without the machine-local private/config.neon.
 * Regenerate deliberately with: UPDATE_CONTAINER_SNAPSHOT=1 vendor/bin/phpunit tests/Unit/ContainerSnapshotTest.php
 */
final class ContainerSnapshotTest extends TestCase
{
    private const string SNAPSHOT = __DIR__ . '/../Fixtures/Container/container.json';

    /** @var array<string, string|null> Original values of the mapped variables, restored after each test */
    private array $environment = [];

    protected function setUp(): void {
        parent::setUp();
        foreach (array_keys(EnvironmentParameters::MAP) as $variable) {
            $value = getenv($variable);
            $this->environment[$variable] = is_string($value) ? $value : null;
            $this->setEnvironment($variable, null);
        }
    }

    protected function tearDown(): void {
        foreach ($this->environment as $variable => $value) {
            $this->setEnvironment($variable, $value);
        }
        parent::tearDown();
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function variants(): array {
        return ['production' => [true], 'debug' => [false]];
    }

    #[Test]
    #[DataProvider('variants')]
    public function the_container_matches_the_snapshot(bool $production): void {
        $container = ContainerSnapshot::compile(ContainerSnapshot::configFiles($production));
        $actual = json_encode(
            ContainerSnapshot::describe($container),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ) . "\n";

        if ($production && getenv('UPDATE_CONTAINER_SNAPSHOT') === '1') {
            file_put_contents(self::SNAPSHOT, $actual);
        }

        self::assertStringEqualsFile(self::SNAPSHOT, $actual);
    }

    #[Test]
    public function every_mapped_parameter_exists_in_the_defaults_with_the_same_type(): void {
        $parameters = ContainerSnapshot::compile(ContainerSnapshot::configFiles(true))->getParameters();

        foreach (EnvironmentParameters::MAP as $variable => [$path, $type]) {
            $default = $parameters;
            foreach (explode('.', $path) as $key) {
                self::assertIsArray($default, $variable);
                self::assertArrayHasKey($key, $default, sprintf('%s maps to the unknown parameter %s', $variable, $path));
                $default = $default[$key];
            }
            self::assertSame($type, get_debug_type($default), sprintf('%s (%s)', $variable, $path));
        }
    }

    #[Test]
    public function environment_variables_override_only_the_parameters_they_name(): void {
        $this->setEnvironment('DB_HOST', 'mariadb.internal');
        $this->setEnvironment('DB_PORT', '3307');
        $this->setEnvironment('GAMES_SYNC_TIMEOUT', '7.5');
        $this->setEnvironment('RR_MEMORY_GUARD', '0.5');

        $default = ContainerSnapshot::describe(ContainerSnapshot::compile(ContainerSnapshot::configFiles(true)));
        self::assertSame('mariadb.internal', $default['parameters']['db']['host']);
        self::assertSame(3307, $default['parameters']['db']['port']);
        self::assertSame(7.5, $default['parameters']['gamesSync']['timeout']);
        self::assertSame(0.5, $default['parameters']['rrMemoryGuard']);

        // Everything else, parameters and services, is the committed default
        $expected = json_decode((string) file_get_contents(self::SNAPSHOT), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($expected);
        self::assertSame($expected['services'], $default['services']);
        self::assertSame($expected['parameters']['db']['database'], $default['parameters']['db']['database']);
        self::assertSame($expected['parameters']['gamesSync']['limit'], $default['parameters']['gamesSync']['limit']);
        self::assertSame($expected['parameters']['redis'], $default['parameters']['redis']);
    }

    #[Test]
    public function a_variable_is_ignored_when_it_is_missing_or_empty(): void {
        $values = ['DB_HOST' => '', 'DB_PORT' => '3307'];

        self::assertSame(
            ['db' => ['port' => 3307]],
            EnvironmentParameters::collect(static fn (string $name): ?string => $values[$name] ?? null),
        );
        self::assertSame([], EnvironmentParameters::collect(static fn (string $name): ?string => null));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidValues(): array {
        return [
            'text as a port'          => ['DB_PORT', 'mysql'],
            'a float as an integer'   => ['GAMES_SYNC_LIMIT', '1.5'],
            'text as a number'        => ['RR_MEMORY_GUARD', 'high'],
        ];
    }

    #[Test]
    #[DataProvider('invalidValues')]
    public function a_value_of_the_wrong_type_fails_loudly(string $variable, string $value): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($variable);

        EnvironmentParameters::collect(static fn (string $name): ?string => $name === $variable ? $value : null);
    }

    private function setEnvironment(string $name, ?string $value): void {
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
            return;
        }
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
    }
}
