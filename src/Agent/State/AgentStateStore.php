<?php

declare(strict_types=1);

namespace App\Agent\State;

/**
 * Where the workers share what the agents report. Nothing here is kept in worker memory.
 */
interface AgentStateStore
{
    public function connection(int $deviceId): ?AgentConnection;

    public function saveConnection(int $deviceId, AgentConnection $connection): void;
}
