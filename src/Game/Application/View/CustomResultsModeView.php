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
     * CS:GO, exactly as the legacy mode decides it: a team is out when its lives less its deaths are 0. Of two teams the
     * one not out wins over the one that is, else the one with more hits; of more teams the one with the most hits among
     * those not out, none when they have no hit.
     */
    private function lastTeamAlive(GameView $game): ?TeamView {
        $remaining = static fn (TeamView $team): int => $team->playerCount * $team->game->lives - $team->getDeaths();
        $teams = $game->teams->getAll();
        if (count($teams) === 2) {
            [$first, $second] = $teams;
            if ($remaining($first) === 0 && $remaining($second) > 0) {
                return $second;
            }
            if ($remaining($first) > 0 && $remaining($second) === 0) {
                return $first;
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
            if ($remaining($team) !== 0 && $team->getHits() > $max) {
                $max = $team->getHits();
                $winner = $team;
            }
        }
        return $winner;
    }
}
