<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

/**
 * The game codes a dry run has seen, over all batches and both systems of the run: a writing run would refuse the
 * second game with a code because the first is stored by then.
 */
final class DryRunCodes
{
    /** @var array<string, string> Legacy game (`evo5:12`) by code */
    private array $games = [];

    /** Whether the code is this game's: it is the first one seen with it */
    public function claim(string $code, string $game): bool {
        return ($this->games[$code] ??= $game) === $game;
    }
}
