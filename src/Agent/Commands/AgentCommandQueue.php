<?php

declare(strict_types=1);

namespace App\Agent\Commands;

/**
 * Commands on their way to an agent and the replies on their way back, shared by every worker.
 *
 * The commands of a device are kept per session (`welcome.session`): a long poll that was left over from an earlier
 * session of the agent waits on the list of that session, so it can never take a command meant for the new one.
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
    public function push(int $deviceId, string $session, AgentCommand $command, int $validSeconds): void;

    /**
     * The commands waiting for the device, oldest first. When there are none and $waitSeconds is above 0, waits up to
     * that long for the first one, then returns it with any others that arrived.
     *
     * @return list<AgentCommand>
     */
    public function drain(int $deviceId, string $session, int $waitSeconds = 0): array;

    /**
     * End a session: forget its commands and wake a poll that still waits for them (it returns nothing). A new session
     * never gets the commands of the old one.
     */
    public function release(int $deviceId, string $session): void;

    public function saveReply(AgentReply $reply): void;

    public function awaitReply(string $commandId, int $timeoutSeconds): ?AgentReply;
}
