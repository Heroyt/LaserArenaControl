<?php

declare(strict_types=1);

namespace App\Agent\Timeline;

use App\GameModels\Game\Game;
use Closure;
use DateTimeInterface;
use Lsr\LgDomain\Game\Game as StoredGame;

/**
 * What a timeline needs of an imported game, from the legacy game or from one of the unified tables.
 */
final readonly class PlayedGame
{
    /**
     * @param Closure(): array<int, array<int, int>> $hits The hit matrix of the result, by shooter and target vest
     */
    private function __construct(
        public string             $code,
        public DateTimeInterface  $start,
        public ?DateTimeInterface $end,
        public Closure            $hits,
    ) {
    }

    /**
     * @template T of \App\GameModels\Game\Team
     * @template P of \App\GameModels\Game\Player
     * @param Game<T, P> $game
     */
    public static function of(Game $game): ?self {
        if (($game->code ?? '') === '' || $game->start === null) {
            return null;
        }

        return new self($game->code, $game->start, $game->end, static function () use ($game): array {
            $matrix = [];
            foreach ($game->players->getAll() as $player) {
                // A player that is not stored under an id (as parsed) has all the hits there are.
                foreach ($player->id === null ? $player->hitPlayers ?? [] : $player->getHitsPlayers() as $hit) {
                    $matrix[(int) $player->vest][(int) $hit->playerTarget->vest] = $hit->count;
                }
            }

            return $matrix;
        });
    }

    public static function stored(StoredGame $game): self {
        return new self($game->code, $game->start, $game->end, static function () use ($game): array {
            $matrix = [];
            foreach ($game->players() as $player) {
                foreach ($player->hitsOnPlayers() as $hit) {
                    $matrix[$player->vest][$hit->target->vest] = $hit->count;
                }
            }

            return $matrix;
        });
    }
}
