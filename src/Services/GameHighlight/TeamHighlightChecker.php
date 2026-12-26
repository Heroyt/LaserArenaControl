<?php

declare(strict_types=1);

namespace App\Services\GameHighlight;

use App\DataObjects\Highlights\HighlightCollection;
use App\Game\Application\View\TeamView;
use App\GameModels\Game\Game;
use App\GameModels\Game\Player;
use App\GameModels\Game\Team;

interface TeamHighlightChecker
{
    /**
     * Check highlights for a team
     *
     * @template P of Player
     * @template G of Game
     *
     * @param  Team<P, G>  $team
     * @param  HighlightCollection  $highlights
     *
     * @return void
     */
    public function checkTeam(Team|TeamView $team, HighlightCollection $highlights): void;
}
