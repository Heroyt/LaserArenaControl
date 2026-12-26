<?php

declare(strict_types=1);

namespace App\Game\Application\Query;

use Lsr\LgDomain\Game\GameType;

/**
 * What the regression models of hits and deaths are fitted on: the finished LaserMaxx Evo5 games.
 */
interface RegressionData
{
    /**
     * One sample for every game, team size and size of an opposing team: the average of the players there. A player of a
     * game with more than two teams counts once against each of them; a player without a team is left out. A game
     * without a mode number counts as the default team or solo mode. The type is the one the game had in the legacy
     * tables: a game the migration made a solo one stays a team sample, so that the models do not change with it.
     *
     * A team game in which players change colour (colour switching, the zombie modes) has no team mates
     * (`Game::hasTeamMates()`) and gives no team sample.
     *
     * @param int|null $modeNumber The games of this legacy mode; null takes the games of every rankable mode
     *
     * @return list<RegressionSample>
     */
    public function samples(RegressionValue $value, GameType $type, ?int $modeNumber = null): array;
}
