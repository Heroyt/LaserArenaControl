<?php

declare(strict_types=1);

namespace Tests\Support\Golden\Model\Evo5;

use App\GameModels\Game\Lasermaxx\Evo5\Game as BaseGame;

/**
 * The application's Evo5 game whose parser creates {@see Player}s that do not read hits from the database.
 */
final class Game extends BaseGame
{
    public string $playerClass = Player::class;
}
