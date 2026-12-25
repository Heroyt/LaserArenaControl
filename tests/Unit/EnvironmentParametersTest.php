<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Di\EnvironmentParameters;
use PHPUnit\Framework\TestCase;

/**
 * The variables of `.env` reach the DI parameters whenever the container is compiled, also when the configuration of
 * the framework comes from its cache and has not read the file in this process.
 */
final class EnvironmentParametersTest extends TestCase
{
    private const array NAMES = ['DB_PASSWORD', 'DB_HOST', 'DB_PORT'];

    /** @var array<string, array{mixed, mixed, string|false}> */
    private array $before = [];
    private string $directory;

    protected function setUp(): void {
        foreach (self::NAMES as $name) {
            $this->before[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
        }
        $this->directory = sys_get_temp_dir() . '/lac-env-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void {
        foreach ($this->before as $name => [$env, $server, $process]) {
            unset($_ENV[$name], $_SERVER[$name]);
            if ($env !== null) {
                $_ENV[$name] = $env;
            }
            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
            putenv($process === false ? $name : $name . '=' . $process);
        }
        @unlink($this->directory . '/.env');
        rmdir($this->directory);
    }

    public function test_variables_of_the_file_are_read_without_the_frameworks_configuration(): void {
        file_put_contents($this->directory . '/.env', "DB_PASSWORD=from-file\nDB_PORT=3307\n");

        $parameters = EnvironmentParameters::collect(EnvironmentParameters::reader($this->directory));

        self::assertSame(['password' => 'from-file', 'port' => 3307], $this->sorted($parameters['db'] ?? null));
    }

    public function test_the_process_environment_wins_over_the_file(): void {
        file_put_contents($this->directory . '/.env', "DB_PASSWORD=from-file\nDB_HOST=file-host\n");
        putenv('DB_PASSWORD=from-process');

        $parameters = EnvironmentParameters::collect(EnvironmentParameters::reader($this->directory));

        self::assertSame(['host' => 'file-host', 'password' => 'from-process'], $this->sorted($parameters['db'] ?? null));
    }

    public function test_an_installation_without_the_file_keeps_the_defaults(): void {
        $parameters = EnvironmentParameters::collect(EnvironmentParameters::reader($this->directory));

        self::assertArrayNotHasKey('db', $parameters);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function sorted(mixed $values): array {
        self::assertIsArray($values);
        ksort($values);
        return $values;
    }
}
