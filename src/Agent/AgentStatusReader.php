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
