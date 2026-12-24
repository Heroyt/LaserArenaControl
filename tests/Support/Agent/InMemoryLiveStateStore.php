<?php

declare(strict_types=1);

namespace Tests\Support\Agent;

use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveGameState;
use App\Agent\Live\LiveStateStore;
use App\Agent\Live\LiveSystemState;

final class InMemoryLiveStateStore implements LiveStateStore
{
    /** @var array<int, LiveSystemState> */
    public array $systems = [];
    /** @var array<string, LiveGameState> */
    public array $games = [];
    /** @var array<string, list<LiveEvent>> */
    public array $rings = [];
    public int $commits = 0;

    public function system(int $systemId): ?LiveSystemState {
        return $this->systems[$systemId] ?? null;
    }

    public function game(int $systemId, string $run, int $gameSeq): ?LiveGameState {
        return $this->games[$systemId . '/' . $run . '/' . $gameSeq] ?? null;
    }

    public function commit(LiveSystemState $system, array $games, array $events, array $whole = []): void {
        foreach ($games as $game) {
            $this->games[$game->systemId . '/' . $game->run . '/' . $game->gameSeq] = $game;
        }
        foreach ($events as $gameSeq => $kept) {
            $key = $system->systemId . '/' . $system->run . '/' . $gameSeq;
            $all = [...($this->rings[$key] ?? []), ...$kept];
            $this->rings[$key] = in_array($gameSeq, $whole, true) ? $all : array_slice($all, -self::MAX_EVENTS_PER_GAME);
        }
        $this->systems[$system->systemId] = $system;
        $this->commits++;
    }

    public function events(int $systemId, string $run, int $gameSeq, int $afterSeq = 0, int $limit = 500): array {
        $key = $systemId . '/' . $run . '/' . $gameSeq;
        return array_slice(
            array_values(array_filter($this->rings[$key] ?? [], static fn (LiveEvent $e): bool => $e->seq > $afterSeq)),
            0,
            $limit,
        );
    }
}
