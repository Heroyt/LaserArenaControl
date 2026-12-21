<?php

declare(strict_types=1);

namespace Tests\Support\Golden\Model\Evo6;

use App\GameModels\Game\Lasermaxx\Evo6\Player as BasePlayer;
use Tests\Support\Golden\Model\WithoutDatabaseHits;

/**
 * Must be named `Player` next to a `PlayerHit`: the hit class name is derived from the player class name.
 */
final class Player extends BasePlayer
{
    use WithoutDatabaseHits;
}
