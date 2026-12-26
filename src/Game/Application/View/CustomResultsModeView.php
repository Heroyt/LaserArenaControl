<?php

declare(strict_types=1);

namespace App\Game\Application\View;

use App\GameModels\Game\GameModes\CustomResultsMode;
use App\GameModels\Game\Lasermaxx\GameModes\CSGO;

/**
 * A mode with its own results template or gate screen.
 */
class CustomResultsModeView extends ModeView implements CustomResultsMode
{
    public function getCustomResultsTemplate(): string {
        assert($this->mode instanceof CustomResultsMode);
        return $this->mode->getCustomResultsTemplate();
    }

    public function getCustomGateScreen(): string {
        assert($this->mode instanceof CustomResultsMode);
        return $this->mode->getCustomGateScreen();
    }

    public function getWin(GameView $game): PlayerView|TeamView|null {
        return $this->mode instanceof CSGO ? $this->lastTeamAlive($game) : parent::getWin($game);
    }

    /**
     * CS:GO: the team left alive, else the one with the most hits (of more than two teams only teams alive count).
     */
    private function lastTeamAlive(GameView $game): ?TeamView {
        $alive = static fn (TeamView $team): bool => $team->playerCount * $team->game->lives - $team->getDeaths() > 0;
        $teams = $game->teams->getAll();
        if (count($teams) === 2) {
            [$first, $second] = $teams;
            if ($alive($first) !== $alive($second)) {
                return $alive($first) ? $first : $second;
            }
            return match ($first->getHits() <=> $second->getHits()) {
                1       => $first,
                -1      => $second,
                default => null,
            };
        }

        $winner = null;
        $max = 0;
        foreach ($teams as $team) {
            if ($alive($team) && $team->getHits() > $max) {
                $max = $team->getHits();
                $winner = $team;
            }
        }
        return $winner;
    }
}
