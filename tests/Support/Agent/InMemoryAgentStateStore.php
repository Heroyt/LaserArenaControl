<?php

declare(strict_types=1);

namespace Tests\Support\Agent;

use App\Agent\State\AgentConnection;
use App\Agent\State\AgentStateStore;

final class InMemoryAgentStateStore implements AgentStateStore
{
    /** @var array<int, AgentConnection> */
    public array $connections = [];

    public function connection(int $deviceId): ?AgentConnection {
        return $this->connections[$deviceId] ?? null;
    }

    public function saveConnection(int $deviceId, AgentConnection $connection): void {
        $this->connections[$deviceId] = $connection;
    }
}
