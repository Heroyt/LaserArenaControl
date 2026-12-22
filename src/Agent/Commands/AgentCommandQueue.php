<?php

declare(strict_types=1);

namespace App\Agent\Commands;

/**
 * Commands on their way to an agent and the replies on their way back, shared by every worker.
 *
 * A request of the agent that waits for commands blocks in {@see self::drain()} without holding anything else, and the
 * caller that waits for a reply blocks in {@see self::awaitReply()}.
 */
interface AgentCommandQueue
{
    /** The longest list of commands kept for one device. */
    public const int MAX_PENDING = 50;

    /**
     * @param int $validSeconds After this time nobody waits for the command any more and it is not handed out
     */
    public function push(int $deviceId, AgentCommand $command, int $validSeconds): void;

    /**
     * The commands waiting for the device, oldest first. When there are none and $waitSeconds is above 0, waits up to
     * that long for the first one, then returns it with any others that arrived.
     *
     * @return list<AgentCommand>
     */
    public function drain(int $deviceId, int $waitSeconds = 0): array;

    /**
     * Forget what is waiting for the device: a new session must never get the commands of the old one.
     */
    public function clear(int $deviceId): void;

    public function saveReply(AgentReply $reply): void;

    public function awaitReply(string $commandId, int $timeoutSeconds): ?AgentReply;
}
