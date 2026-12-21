<?php

declare(strict_types=1);

namespace Tests\Support\Golden\Model;

use App\GameModels\Game\PlayerHit;
use Override;

/**
 * A player that never asks the database for its hits.
 *
 * `Player::getHitsPlayers()` loads the hits from the database whenever the player has none, which is the case for a
 * player without a `HITS` row in the file. Nothing is saved in the golden-file harness, so there is nothing to load.
 */
trait WithoutDatabaseHits
{
    /**
     * @return PlayerHit<static>[]
     */
    #[Override]
    public function loadHits(): array {
        $this->hitPlayers ??= [];
        return $this->hitPlayers;
    }
}
