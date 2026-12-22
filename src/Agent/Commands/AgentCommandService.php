<?php

declare(strict_types=1);

namespace App\Agent\Commands;

use App\Agent\AgentStatusReader;
use App\Devices\DeviceRegistry;
use App\Exceptions\ConnectionTimeoutException;

/**
 * The command API (LAC-34): sends a command to the agent of a system and waits for its reply.
 *
 * The command goes into the device's queue; the agent takes it with its long poll (or with its next heartbeat) and
 * answers with a `reply`, which the message handler puts where this call waits for it. Both waits are blocking Redis
 * pops, so the call holds one worker for at most the timeout of the command (30 s, 3 s for `status`), as the TCP call of
 * `LMXController` did.
 *
 * A command is only sent to an agent that has been heard from lately: a command into a dead connection would only wait
 * for its timeout.
 */
readonly class AgentCommandService
{
    public function __construct(
        private DeviceRegistry    $registry,
        private AgentStatusReader $status,
        private AgentCommandQueue $queue,
    ) {
    }

    /**
     * @param array<string, string> $params Fields of the message besides `type` and `id`
     * @throws AgentUnavailableException No agent for the system, or it is offline
     * @throws ConnectionTimeoutException The agent did not answer in time
     */
    public function send(int $systemId, AgentCommandType $type, array $params = [], ?int $timeoutSeconds = null): AgentReply {
        $device = $this->registry->agentForSystem($systemId);
        if ($device === null) {
            throw new AgentUnavailableException('No LaserMaxx PC agent is registered for this system.');
        }
        $status = $this->status->forDevice($device);
        if ( ! $status->isOnline() || $status->connection === null) {
            throw new AgentUnavailableException('The LaserMaxx PC agent of this system is offline.');
        }

        $timeout = $timeoutSeconds ?? $type->timeoutSeconds();
        $command = new AgentCommand('c-' . bin2hex(random_bytes(8)), $type, $params);
        // To the session the agent is in now: a poll left over from an earlier session cannot take it.
        $this->queue->push($device->id, $status->connection->session, $command, $timeout);

        $reply = $this->queue->awaitReply($command->id, $timeout);
        if ($reply === null) {
            throw new ConnectionTimeoutException(
                sprintf('The LaserMaxx PC agent did not answer the %s command in %d s.', $type->value, $timeout),
                0,
                $timeout,
            );
        }
        return $reply;
    }
}
