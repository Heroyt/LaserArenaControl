<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Closure;
use Lsr\Caching\Cache;
use Lsr\Core\App;
use Lsr\Db\Connection;
use Lsr\Db\DB;
use Lsr\Serializer\Mapper;
use Nette\Caching\Storages\DevNullStorage;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;

/**
 * Runs code that may only read, whatever it calls: while it runs, the application's database is a connection of its own
 * whose session is read-only and is never reopened, and the application's cache keeps nothing.
 *
 * Both are process wide (the `DB` facade and the `cache` service), so this is for a console command, not for a request.
 */
final readonly class ReadOnlyRun
{
    /**
     * @param array<string, mixed>|null $config The database to read; null is the application's
     */
    public function __construct(private Mapper $mapper, private ?array $config = null) {
    }

    /**
     * @template T
     *
     * @param Closure(Connection): T $run Gets the read-only connection
     *
     * @return T
     */
    public function __invoke(Closure $run): mixed {
        $container = App::getContainer();
        $config = $this->config ?? $container->getParameters()['db'] ?? throw new RuntimeException('No database is configured.');
        /** @var array<string, mixed> $config */
        // A reopened connection would be a new session, which is not read-only
        $config['autoReconnect'] = false;
        $config['lazy'] = false;

        $cache = new Cache(new DevNullStorage());
        /** @phpstan-ignore argument.type */
        $connection = new Connection($cache, $this->mapper, $config, 'read-only', new NullLogger());
        $connection->query('SET SESSION TRANSACTION READ ONLY');

        $originalConnection = DB::getConnection();
        $originalCache = $container->getService('cache');
        $container->removeService('cache');
        $container->addService('cache', $cache);
        DB::init($connection);
        try {
            return $run($connection);
        } finally {
            DB::init($originalConnection);
            $container->removeService('cache');
            $container->addService('cache', $originalCache);
            try {
                $connection->close();
            } catch (Throwable) {
                // A lost connection has nothing to close
            }
        }
    }
}
