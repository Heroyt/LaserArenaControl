<?php

declare(strict_types=1);

namespace Tests\Support\Golden\Model\Evo6;

use App\GameModels\Game\Lasermaxx\Evo6\Game as BaseGame;

/**
 * The application's Evo6 game whose parser creates {@see Player}s that do not read hits from the database.
 */
final class Game extends BaseGame
{
    public string $playerClass = Player::class;
}
