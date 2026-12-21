<?php

declare(strict_types=1);

namespace App\Competition\Services;

use App\Competition\Models\Game as TournamentGame;
use App\Competition\Models\GameTeam;
use App\Core\App;
use App\Core\Extensions\GameDataExtensionInterface;
use App\GameModels\Game\Game;
use App\GameModels\Game\Player;
use App\GameModels\Game\Team;
use Dibi\Row;

class GameDataExtension implements GameDataExtensionInterface
{
    public function init(Game|Team|Player $game): void {
        $game->hook('reorder', [$this, 'reorder']);
    }

    public function parseRow(Row $row, Game|Team|Player $game): void {
        $game->tournamentGame = TournamentGame::query()->where('[code] = %s', $game->code)->first();
    }

    /**
     * @inheritDoc
     */
    public function addQueryData(array &$data, Game|Team|Player $game): void {
    }

    /**
     * @inheritDoc
     */
    public function addJsonData(array &$data, Game|Team|Player $game): void {
        $data['tournamentGame'] = $game->tournamentGame?->id;
        $data['tournament'] = $game->tournamentGame?->tournament->id;
    }

    public function save(Game|Team|Player $game): bool {
        if (isset($game->tournamentGame)) {
            $game->tournamentGame->code = $game->code;
            if ( ! $game->tournamentGame->save()) {
                return false;
            }

            $tournamentProvider = App::getServiceByType(TournamentProvider::class);
            $tournamentProvider->recalcTeamPoints($game->tournamentGame->tournament);
            $tournamentProvider->cleanTournamentCache($game->tournamentGame->tournament);
        }
        return true;
    }

    public function reorder(Game $game): void {
        if ( ! isset($game->tournamentGame) || $game->mode === null) {
            return;
        }
        $win = $game->mode->getWin($game);
        /** @var Team $team */
        foreach ($game->teams as $team) {
            /** @var GameTeam $tournamentTeam */
            foreach ($game->tournamentGame->teams as $tournamentTeam) {
                if ($team->tournamentTeam->id !== $tournamentTeam->team->id) {
                    continue;
                }
                $tournamentTeam->team->points -= $tournamentTeam->points;
                $tournamentTeam->score = $team->score;
                $tournamentTeam->position = $team->position;
                if ( ! isset($win)) {
                    $tournamentTeam->points = $team->tournamentTeam->tournament->points->draw;
                } elseif ($win === $team) {
                    $tournamentTeam->points = $team->tournamentTeam->tournament->points->win;
                } else {
                    $tournamentTeam->points = $team->tournamentTeam->tournament->points->loss;
                }
                $tournamentTeam->team->points += $tournamentTeam->points;
                break;
            }
        }
    }
}
