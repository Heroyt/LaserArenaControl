<?php

declare(strict_types=1);

namespace App\Agent;

use App\Agent\Protocol\AgentMessageHandler;
use App\Agent\State\AgentStateStore;
use App\Devices\Device;
use App\Devices\DeviceRegistry;
use Psr\Clock\ClockInterface;

readonly class AgentStatusReader
{
    public function __construct(
        private DeviceRegistry  $registry,
        private AgentStateStore $store,
        private ClockInterface  $clock,
        private int             $heartbeatSeconds = 15,
    ) {
    }

    public function forSystem(int $systemId): AgentStatus {
        $device = $this->registry->agentForSystem($systemId);
        if ($device === null) {
            return new AgentStatus(AgentStatus::NONE);
        }

        return $this->forDevice($device);
    }

    /**
     * The console state (`STANDBY`, `ARMED`, ...) the agent of the system reported with its last `state`, when that is
     * recent enough (within twice the heartbeat) and the agent is online; otherwise null.
     */
    public function freshConsoleState(int $systemId): ?string {
        $status = $this->forSystem($systemId);
        $stateAt = $status->connection?->stateAt;
        $console = $status->connection?->state['console'] ?? null;
        if ( ! $status->isOnline() || $stateAt === null || $console === null) {
            return null;
        }
        $age = $this->clock->now()->getTimestamp() - $stateAt->getTimestamp();
        return $age <= AgentMessageHandler::OFFLINE_AFTER_HEARTBEATS * $this->heartbeatSeconds ? $console : null;
    }

    /**
     * The state of this very device, also when it is not the system's active agent any more.
     */
    public function forDevice(Device $device): AgentStatus {
        $connection = $this->store->connection($device->id);
        $lastSeen = $connection?->lastSeenAt;
        $online = $lastSeen !== null
            && $this->clock->now()->getTimestamp() - $lastSeen->getTimestamp()
            <= AgentMessageHandler::OFFLINE_AFTER_HEARTBEATS * $this->heartbeatSeconds;

        return new AgentStatus(
            $online ? AgentStatus::ONLINE : AgentStatus::OFFLINE,
            $device,
            $connection,
            $lastSeen ?? $device->lastSeenAt,
        );
    }
}
