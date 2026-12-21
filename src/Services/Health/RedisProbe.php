<?php

declare(strict_types=1);

namespace App\Services\Health;

use Nette\DI\Container;
use Override;
use Redis;
use RuntimeException;

/**
 * The Redis (KeyDB) connection used by the cache and the sessions answers a PING.
 *
 * The connection is taken from the container only when checked: when Redis is down, creating the service fails and
 * that must be reported as a failed check, not as a failure to build this probe.
 */
final readonly class RedisProbe implements HealthProbe
{
    public function __construct(
        private Container $container,
        private string    $serviceName = 'redis',
    ) {
    }

    #[Override]
    public function name(): string {
        return 'redis';
    }

    #[Override]
    public function check(): void {
        $redis = $this->container->getService($this->serviceName);
        if ( ! $redis instanceof Redis) {
            throw new RuntimeException('Service "' . $this->serviceName . '" is not a Redis connection.');
        }
        if ($redis->ping() === false) {
            throw new RuntimeException('Redis did not answer PING.');
        }
    }
}
