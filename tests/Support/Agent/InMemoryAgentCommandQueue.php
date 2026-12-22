<?php

declare(strict_types=1);

namespace Tests\Support\Agent;

use App\Agent\Commands\AgentCommand;
use App\Agent\Commands\AgentCommandQueue;
use App\Agent\Commands\AgentReply;

/**
 * A queue without Redis. It does not block: a wait on an empty queue returns at once. `$answer` plays the agent: it
 * gets every pushed command and may return the reply the caller then finds waiting.
 */
final class InMemoryAgentCommandQueue implements AgentCommandQueue
{
    /** @var array<int, list<AgentCommand>> */
    public array $commands = [];
    /** @var array<string, AgentReply> */
    public array $replies = [];
    /** @var list<AgentCommand> */
    public array $pushed = [];
    /** @var (callable(AgentCommand): ?AgentReply)|null */
    public $answer = null;

    public function push(int $deviceId, AgentCommand $command, int $validSeconds): void {
        $this->commands[$deviceId][] = $command;
        $this->pushed[] = $command;
        if ($this->answer !== null && ($reply = ($this->answer)($command)) !== null) {
            $this->saveReply($reply);
        }
    }

    public function drain(int $deviceId, int $waitSeconds = 0): array {
        $commands = $this->commands[$deviceId] ?? [];
        $this->commands[$deviceId] = [];
        return $commands;
    }

    public function clear(int $deviceId): void {
        $this->commands[$deviceId] = [];
    }

    public function saveReply(AgentReply $reply): void {
        $this->replies[$reply->id] = $reply;
    }

    public function awaitReply(string $commandId, int $timeoutSeconds): ?AgentReply {
        $reply = $this->replies[$commandId] ?? null;
        unset($this->replies[$commandId]);
        return $reply;
    }
}
