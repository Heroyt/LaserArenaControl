<?php

declare(strict_types=1);

namespace App\Agent\Live;

use JsonException;
use Redis;

readonly class RedisLiveStateStore implements LiveStateStore
{
    /** Live state is only interesting while a game is on or just ended. */
    public const int TTL_SECONDS = 6 * 3600;

    public function __construct(
        private Redis  $redis,
        private string $prefix = 'lac:live:',
    ) {
    }

    public function system(int $systemId): ?LiveSystemState {
        $data = $this->read($this->prefix . $systemId . ':system');
        return $data === null ? null : LiveSystemState::fromArray($data);
    }

    public function game(int $systemId, string $run, int $gameSeq): ?LiveGameState {
        $data = $this->read($this->gameKey($systemId, $run, $gameSeq) . ':state');
        return $data === null ? null : LiveGameState::fromArray($data);
    }

    public function commit(LiveSystemState $system, array $games, array $events, array $whole = []): void {
        $this->redis->multi();
        foreach ($games as $game) {
            $this->redis->setEx(
                $this->gameKey($game->systemId, $game->run, $game->gameSeq) . ':state',
                self::TTL_SECONDS,
                json_encode($game->toArray(), JSON_THROW_ON_ERROR),
            );
        }
        foreach ($events as $gameSeq => $kept) {
            if ($kept === []) {
                continue;
            }
            $key = $this->gameKey($system->systemId, $system->run, $gameSeq) . ':events';
            $this->redis->rPush(
                $key,
                ...array_map(static fn (LiveEvent $event): string => json_encode($event->toArray(), JSON_THROW_ON_ERROR), $kept),
            );
            if ( ! in_array($gameSeq, $whole, true)) {
                $this->redis->lTrim($key, -self::MAX_EVENTS_PER_GAME, -1);
            }
            $this->redis->expire($key, self::TTL_SECONDS);
        }
        // Last, so that a reader which sees the new `lastSeq` finds everything the batch wrote.
        $this->redis->setEx(
            $this->prefix . $system->systemId . ':system',
            self::TTL_SECONDS,
            json_encode($system->toArray(), JSON_THROW_ON_ERROR),
        );
        $this->redis->exec();
    }

    public function events(int $systemId, string $run, int $gameSeq, int $afterSeq = 0, int $limit = 500): array {
        $lines = $this->redis->lRange($this->gameKey($systemId, $run, $gameSeq) . ':events', 0, -1);
        $events = [];
        foreach (is_array($lines) ? $lines : [] as $line) {
            try {
                $row = json_decode((string) $line, true, LiveEvent::JSON_DEPTH, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }
            $event = is_array($row) ? LiveEvent::fromArray($row) : null;
            if ($event !== null && $event->seq > $afterSeq) {
                $events[] = $event;
                if (count($events) >= $limit) {
                    break;
                }
            }
        }
        return $events;
    }

    private function gameKey(int $systemId, string $run, int $gameSeq): string {
        // The run is the agent's own random id: keep whatever it sent out of the key's structure. Always hex, so an empty
        // run (an empty segment) can never be the same key as a run that happens to be called `none`.
        return $this->prefix . $systemId . ':' . bin2hex($run) . ':' . $gameSeq;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function read(string $key): ?array {
        $json = $this->redis->get($key);
        if ( ! is_string($json)) {
            return null;
        }
        try {
            $data = json_decode($json, true, LiveEvent::JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        /** @var array<string, mixed>|null */
        return is_array($data) ? $data : null;
    }
}
