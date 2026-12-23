<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use JsonException;
use Redis;
use RuntimeException;

/**
 * Only one migration writes at a time. The lock is short-lived and the running process renews it game by game, so a
 * run that was killed holds it for {@see self::TTL} seconds at most. It names its holder, and another run can take it
 * over; a holder that is still alive then stops before its next game.
 */
final class MigrationLock
{
    public const int TTL = 120;

    private const string KEY = 'games-migrate:lock';

    private const string RENEW = "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('expire', KEYS[1], ARGV[2]) end return 0";

    private const string RELEASE = "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) end return 0";

    /** What this process stored under the key while it holds the lock */
    private ?string $held = null;

    public function __construct(private readonly Redis $redis) {
    }

    /**
     * @param bool $takeOver Take the lock even when another process holds it
     *
     * @throws JsonException
     */
    public function acquire(bool $takeOver = false): bool {
        $value = json_encode(
            [
                'host'    => (string) gethostname(),
                'pid'     => getmypid(),
                'started' => date(DATE_ATOM),
                'token'   => bin2hex(random_bytes(8)),
            ],
            JSON_THROW_ON_ERROR,
        );
        $options = $takeOver ? ['ex' => self::TTL] : ['nx', 'ex' => self::TTL];
        if ($this->redis->set(self::KEY, $value, $options) !== true) {
            return false;
        }
        $this->held = $value;

        return true;
    }

    /** Who holds the lock and for how long it stays without being renewed; null when nobody does. */
    public function holder(): ?string {
        $value = $this->redis->get(self::KEY);
        if ( ! is_string($value)) {
            return null;
        }
        $holder = json_decode($value, true);
        if ( ! is_array($holder)) {
            return 'an unknown process';
        }

        return sprintf(
            'process %s on %s, started %s (the lock expires in %d s unless it is renewed)',
            is_int($holder['pid'] ?? null) ? $holder['pid'] : '?',
            is_string($holder['host'] ?? null) ? $holder['host'] : '?',
            is_string($holder['started'] ?? null) ? $holder['started'] : '?',
            max(0, (int) $this->redis->ttl(self::KEY)),
        );
    }

    /**
     * @throws RuntimeException The lock is not ours any more: it expired or another run took it over
     */
    public function renew(): void {
        if ($this->held !== null && $this->redis->eval(self::RENEW, [self::KEY, $this->held, self::TTL], 1) !== 1) {
            throw new RuntimeException('The migration lock was lost: it expired or another run took it over.');
        }
    }

    public function release(): void {
        if ($this->held !== null) {
            $this->redis->eval(self::RELEASE, [self::KEY, $this->held], 1);
            $this->held = null;
        }
    }
}
