<?php

declare(strict_types=1);

namespace App\DataObjects\NewGame;

class GameLoadData
{
    /** @var PlayerLoadData[] */
    public array $players = [];
    /** @var TeamLoadData[] */
    public array $teams = [];
    public int $playerCount = 0;
    public ?int $playlist = null;
    public ?ModeLoadData $mode = null;
    public ?MusicLoadData $music = null;
    public ?GroupLoadData $group = null;

    // The fields below have no default: a game that was sent without one is listed without it too.

    public ?bool $hideResults;
    /** "Hidden random teams" of the mode "Barvičky". */
    public ?bool $hiddenTeams;
    public ?TableLoadData $table;

    public function addPlayer(PlayerLoadData $player): void {
        $this->players[$player->vest] = $player;
    }

    public function removePlayer(PlayerLoadData $player): void {
        if (isset($this->players[$player->vest])) {
            unset($this->players[$player->vest]);
        }
    }

    public function addTeam(TeamLoadData $team): void {
        $this->teams[$team->color] = $team;
    }

    public function removeTeam(TeamLoadData $team): void {
        if (isset($this->teams[$team->color])) {
            unset($this->teams[$team->color]);
        }
    }
}
