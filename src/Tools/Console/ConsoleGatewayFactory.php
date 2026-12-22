<?php

declare(strict_types=1);

namespace App\Tools\Console;

use App\Agent\AgentStatusReader;
use App\Agent\Commands\AgentCommandService;
use App\Devices\DeviceRegistry;
use App\Models\System;
use App\Services\FeatureConfig;

/**
 * Chooses how a system's console is driven. The TCP control app (`LMXController`) stays the default; the PC agent is
 * used only when the `agentcontrol` feature is on (`FEATURE_AGENTCONTROL`) and an agent is registered for the system,
 * so the switch is per system and a system without an agent keeps working as before.
 */
readonly class ConsoleGatewayFactory
{
    public const string FEATURE = 'agentcontrol';

    public function __construct(
        private FeatureConfig       $features,
        private DeviceRegistry      $registry,
        private AgentCommandService $commands,
        private AgentStatusReader   $status,
        private GameLoadFileReader  $loadFile,
    ) {
    }

    /**
     * @return ConsoleGateway|null Null when the system has neither an agent to use nor a console IP
     */
    public function forSystem(System $system): ?ConsoleGateway {
        if ($this->features->isFeatureEnabled(self::FEATURE) && $system->id !== null && $this->registry->agentForSystem($system->id) !== null) {
            return new AgentConsoleGateway($system, $this->commands, $this->status, $this->loadFile);
        }
        if ($system->systemIp === '') {
            return null;
        }
        return new LmxTcpConsoleGateway($system->systemIp);
    }
}
