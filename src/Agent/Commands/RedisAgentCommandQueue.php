<?php

declare(strict_types=1);

namespace App\Agent\Commands;

use JsonException;
use Psr\Clock\ClockInterface;
use Redis;

/**
 * A Redis list per device for the commands and a list per command for its reply: blocking pops (`BLPOP`) let both
 * waits sleep in Redis instead of polling. Every key expires, so nothing stays behind a dead agent or caller.
 *
 * A blocking pop occupies the connection of its worker, which is one connection per worker; the pool must therefore
 * be larger than the number of agents (see the README).
 */
readonly class RedisAgentCommandQueue implements AgentCommandQueue
{
    private const int KEY_TTL_SECONDS = 120;

    public function __construct(
        private Redis          $redis,
        private ClockInterface $clock,
        private string         $prefix = 'lac:agent:',
    ) {
    }

    public function push(int $deviceId, string $session, AgentCommand $command, int $validSeconds): void {
        $key = $this->commandsKey($deviceId, $session);
        $this->redis->multi();
        $this->redis->rPush(
            $key,
            json_encode(
                [
                    'until'   => $this->clock->now()->getTimestamp() + $validSeconds,
                    'message' => $command->toMessage(),
                ],
                JSON_THROW_ON_ERROR,
            ),
        );
        $this->redis->lTrim($key, -self::MAX_PENDING, -1);
        $this->redis->expire($key, self::KEY_TTL_SECONDS);
        $this->redis->exec();
    }

    public function drain(int $deviceId, string $session, int $waitSeconds = 0): array {
        $key = $this->commandsKey($deviceId, $session);
        $raw = [];
        while (($line = $this->redis->lPop($key)) !== false) {
            $raw[] = $line;
        }
        if ($raw === [] && $waitSeconds > 0) {
            $popped = $this->redis->blPop([$key], $waitSeconds);
            if (is_array($popped) && isset($popped[1])) {
                $raw[] = $popped[1];
                while (($line = $this->redis->lPop($key)) !== false) {
                    $raw[] = $line;
                }
            }
        }

        $now = $this->clock->now()->getTimestamp();
        $commands = [];
        foreach ($raw as $line) {
            $command = $this->decode((string) $line, $now);
            if ($command !== null) {
                $commands[] = $command;
            }
        }
        return $commands;
    }

    public function release(int $deviceId, string $session): void {
        $key = $this->commandsKey($deviceId, $session);
        $this->redis->multi();
        $this->redis->del($key);
        // A poll blocked on the list wakes up on this and finds nothing it may hand out (it is long expired).
        $this->redis->rPush($key, json_encode(['until' => 0, 'message' => null], JSON_THROW_ON_ERROR));
        $this->redis->expire($key, 10);
        $this->redis->exec();
    }

    public function saveReply(AgentReply $reply): void {
        $key = $this->replyKey($reply->id);
        $this->redis->multi();
        $this->redis->rPush($key, json_encode($reply->toArray(), JSON_THROW_ON_ERROR));
        $this->redis->expire($key, self::KEY_TTL_SECONDS);
        $this->redis->exec();
    }

    public function awaitReply(string $commandId, int $timeoutSeconds): ?AgentReply {
        $popped = $this->redis->blPop([$this->replyKey($commandId)], max(1, $timeoutSeconds));
        if ( ! is_array($popped) || ! isset($popped[1])) {
            return null;
        }
        try {
            $data = json_decode((string) $popped[1], true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        return is_array($data) ? AgentReply::fromArray($data) : null;
    }

    private function decode(string $line, int $now): ?AgentCommand {
        try {
            $data = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if ( ! is_array($data) || ! is_int($data['until'] ?? null) || $data['until'] <= $now || ! is_array($data['message'] ?? null)) {
            // Nobody waits for it any more. `until` is a whole second, the caller waits up to a fraction of a second past it:
            // at the second itself the command may already be too late, so it is dropped (`<=`, not `<`).
            return null;
        }
        $message = $data['message'];
        $type = is_string($message['type'] ?? null) ? AgentCommandType::tryFrom($message['type']) : null;
        $id = $message['id'] ?? null;
        if ($type === null || ! is_string($id)) {
            return null;
        }
        $params = [];
        foreach ($message as $name => $value) {
            if ($name !== 'type' && $name !== 'id' && is_string($name) && is_string($value)) {
                $params[$name] = $value;
            }
        }
        return new AgentCommand($id, $type, $params);
    }

    private function commandsKey(int $deviceId, string $session): string {
        return $this->prefix . $deviceId . ':commands:' . bin2hex($session);
    }

    private function replyKey(string $commandId): string {
        return $this->prefix . 'reply:' . bin2hex($commandId);
    }
}
