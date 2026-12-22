<?php

declare(strict_types=1);

namespace App\Agent\State;

use JsonException;
use Redis;

readonly class RedisAgentStateStore implements AgentStateStore
{
    /** The record outlives the connection so the UI can say when an agent was last seen. */
    private const int CONNECTION_TTL_SECONDS = 7 * 86400;

    public function __construct(
        private Redis $redis,
        private string $prefix = 'lac:agent:',
    ) {
    }

    public function connection(int $deviceId): ?AgentConnection {
        $json = $this->redis->get($this->prefix . $deviceId . ':connection');
        if ( ! is_string($json)) {
            return null;
        }
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        return is_array($data) ? AgentConnection::fromArray($data) : null;
    }

    public function saveConnection(int $deviceId, AgentConnection $connection): void {
        $this->redis->setEx(
            $this->prefix . $deviceId . ':connection',
            self::CONNECTION_TTL_SECONDS,
            json_encode($connection->toArray(), JSON_THROW_ON_ERROR),
        );
    }
}
