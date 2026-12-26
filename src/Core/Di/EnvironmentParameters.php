<?php

declare(strict_types=1);

namespace App\Core\Di;

use Dotenv\Dotenv;
use InvalidArgumentException;

/**
 * Maps environment variables to the DI parameters they override.
 *
 * Only the variables that are set (and not empty) produce a value: everything else keeps the default from the neon
 * files, so an installation without these variables behaves exactly as before. The mapping is evaluated when the
 * container is compiled; changing a variable needs the compiled container to be cleaned (`cache:clean -d`, done by
 * `start.sh`).
 *
 * @phpstan-type ParameterType 'string'|'int'|'float'|'bool'
 */
final class EnvironmentParameters
{
    /**
     * Environment variable => [parameter path in dot notation, type of the value].
     *
     * The database connection: the password has no default in the neon files, so an installation names it here (or in
     * `private/config.neon`). `DB_DATABASE` is what the compose files of this repository set; `DB_NAME` wins over it.
     *
     * @var array<string, array{string, ParameterType}>
     */
    public const array MAP = [
        'DB_HOST'                                       => ['db.host', 'string'],
        'DB_PORT'                                       => ['db.port', 'int'],
        'DB_DATABASE'                                   => ['db.database', 'string'],
        'DB_NAME'                                       => ['db.database', 'string'],
        'DB_USER'                                       => ['db.user', 'string'],
        'DB_PASSWORD'                                   => ['db.password', 'string'],
        'REDIS_HOST'                                    => ['redis.host', 'string'],
        'REDIS_PORT'                                    => ['redis.port', 'int'],
        'GOTENBERG_HOST'                                => ['gotenberg.host', 'string'],
        'GOTENBERG_PORT'                                => ['gotenberg.port', 'int'],
        'GAMES_SYNC_LIMIT'                              => ['gamesSync.limit', 'int'],
        'GAMES_SYNC_TIMEOUT'                            => ['gamesSync.timeout', 'float'],
        'FAIR_TEAMS_MAX_ITERATIONS'                     => ['fairTeams.maxIterations', 'int'],
        'FAIR_TEAMS_MAX_ITERATIONS_WITHOUT_IMPROVEMENT' => ['fairTeams.maxIterationsWithoutImprovement', 'int'],
        'RR_MEMORY_GUARD'                               => ['rrMemoryGuard', 'float'],
        'LAC_MODE_SNAPSHOT'                             => ['modeSnapshot.enabled', 'bool'],
        'LAC_MODE_MAPPING'                              => ['modeSnapshot.mappingFile', 'string'],
        'LAC_TLS_CERT'                                  => ['telemetry.certificate', 'string'],
        'LAC_DOMAIN_IMPORT_SHADOW'                      => ['domainImport.shadow', 'bool'],
        'LAC_UNIFIED_GAMES'                             => ['unifiedGames.enabled', 'bool'],
    ];

    /**
     * @param  callable(string): ?string  $lookup  Returns the value of an environment variable, null when not set
     *
     * @return array<string, mixed> Nested parameters, ready to be merged over the defaults
     * @throws InvalidArgumentException When a variable does not hold a value of the expected type
     */
    public static function collect(callable $lookup): array {
        $parameters = [];
        foreach (self::MAP as $variable => [$path, $type]) {
            $raw = $lookup($variable);
            if ($raw === null || $raw === '') {
                continue;
            }

            $parameters = self::set($parameters, explode('.', $path), self::cast($variable, $raw, $type));
        }
        return $parameters;
    }

    /**
     * Reads one variable: the environment of the process first, then the `.env` file of the directory.
     *
     * The file is read here and not taken from the framework's configuration: that one skips it when its own cache is
     * valid, and the container is compiled in such processes too.
     *
     * @return callable(string): ?string
     */
    public static function reader(string $directory): callable {
        Dotenv::createImmutable($directory)->safeLoad();
        return static function (string $name): ?string {
            // The process first: phpdotenv does not see a variable that exists only in getenv()
            $process = getenv($name);
            $value = $process !== false ? $process : ($_ENV[$name] ?? $_SERVER[$name] ?? null);
            return is_string($value) ? $value : null;
        };
    }

    /**
     * @param  array<string, mixed>  $tree
     * @param  non-empty-list<string>  $path
     *
     * @return array<string, mixed>
     */
    private static function set(array $tree, array $path, string | int | float | bool $value): array {
        $key = array_shift($path);
        if ($path === []) {
            $tree[$key] = $value;
            return $tree;
        }

        $branch = $tree[$key] ?? [];
        assert(is_array($branch));
        /** @var array<string, mixed> $branch */
        $tree[$key] = self::set($branch, $path, $value);
        return $tree;
    }

    /**
     * @param  ParameterType  $type
     */
    private static function cast(string $variable, string $value, string $type): string | int | float | bool {
        switch ($type) {
            case 'int':
                $int = filter_var($value, FILTER_VALIDATE_INT);
                if ($int === false) {
                    throw new InvalidArgumentException(
                        sprintf('Environment variable %s must be an integer, "%s" given.', $variable, $value),
                    );
                }
                return $int;
            case 'float':
                $float = filter_var($value, FILTER_VALIDATE_FLOAT);
                if ($float === false) {
                    throw new InvalidArgumentException(
                        sprintf('Environment variable %s must be a number, "%s" given.', $variable, $value),
                    );
                }
                return $float;
            case 'bool':
                $bool = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
                if ($bool === null) {
                    throw new InvalidArgumentException(
                        sprintf('Environment variable %s must be true or false, "%s" given.', $variable, $value),
                    );
                }
                return $bool;
            default:
                return $value;
        }
    }
}
