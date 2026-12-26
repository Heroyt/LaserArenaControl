<?php

declare(strict_types=1);

namespace App\Models\Group;

use App\GameModels\Game\Game;
use App\GameModels\Game\GameModes\AbstractMode;
use App\GameModels\Game\Player as GamePlayer;

class PlayerModeAggregate
{
    use PlayerAggregate;

    public function __construct(
        public readonly AbstractMode $mode,
    ) {
    }

    /**
     * @template P of GamePlayer
     * @template T of \App\GameModels\Game\Team
     * @template G of Game<T,P>
     * @param  P  $player
     * @param  G|null  $game
     * @return void
     */
    public function addGame(GamePlayer $player, ?Game $game = null): void {
        if ( ! isset($game)) {
            $game = $player->game;
        }

        $this->addResult(
            $player->skill,
            $player->accuracy,
            $player->score,
            $player->hits,
            $player->deaths,
            $player->shots,
            $player->vest,
            $game->code,
        );
    }

    /** What the player did in one game of the mode; a game counted already is left out. */
    public function addResult(
        int        $skill,
        int        $accuracy,
        int        $score,
        int        $hits,
        int        $deaths,
        int        $shots,
        int|string $vest,
        string     $code,
    ): void {
        // Prevent duplicate adding
        if (in_array($code, $this->gameCodes, true)) {
            return;
        }

        $this->playCount++;

        // Add values
        $this->skills[] = $skill;
        $this->accuracies[] = $accuracy;
        $this->scores[] = $score;
        $this->hits[] = $hits;
        $this->deaths[] = $deaths;
        $this->accuracies[] = $accuracy;
        $this->shots[] = $shots;

        // Add vest
        if ( ! isset($this->vests[$vest])) {
            $this->vests[$vest] = 0;
        }
        $this->vests[$vest]++;

        // Log game code
        $this->gameCodes[] = $code;
    }
}
