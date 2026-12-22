<?php

declare(strict_types=1);

use App\Competition\Controllers\Api\Tournaments;
use App\Competition\Controllers\SettingsController;
use App\Competition\Controllers\TournamentController;
use App\Competition\Controllers\TournamentResults;
use Lsr\Core\Routing\Router;

/** @var Router $this */

$tournamentGroup = $this->group('tournament')
    ->get('', [TournamentController::class, 'index'])
    ->name('tournaments')
    ->get('create', [TournamentController::class, 'create'])
    ->name('tournament-create')
    ->post('create', [TournamentController::class, 'createProcess'])
    ->get('old', [TournamentController::class, 'oldTournaments'])
    ->get('sync', [TournamentController::class, 'sync']);

$tournamentGroup->group('{id}')
    ->get('', [TournamentController::class, 'show'])
    ->get('rozlos', [TournamentController::class, 'rozlos'])->name('tournament-rozlos')
    ->get('results', [TournamentResults::class, 'results'])->name('tournament-results')
    ->post('results/points', [TournamentResults::class, 'updateTeamPoints'])
    ->get('gate', [TournamentResults::class, 'gate'])->name('gate-tournament')
    ->get('gate/{gate}', [TournamentResults::class, 'gate'])->name('gate-slug-tournament')
    ->get('ops', [TournamentController::class, 'ops'])->name('tournament-ops')
    ->post('ops/pair', [TournamentController::class, 'opsPairImportedGame'])
    ->post('ops/recover', [TournamentController::class, 'opsRecover'])
    ->get('teams', [TournamentController::class, 'teams'])->name('tournament-teams')
    ->post('teams', [TournamentController::class, 'teams'])
    ->get('teams/auto', [TournamentController::class, 'autoTeams'])->name('tournament-teams-auto')
    ->post('teams/auto', [TournamentController::class, 'autoTeams'])
    ->get('players', [TournamentController::class, 'players'])->name('tournament-players')
    ->post('players', [TournamentController::class, 'players'])
    ->post('rozlos', [TournamentController::class, 'rozlosProcess'])
    ->get('rozlos/clear', [TournamentController::class, 'rozlosClear'])
    ->post('rozlos/clear', [TournamentController::class, 'rozlosClear'])
    ->post('rozlos/game/add', [TournamentController::class, 'addTournamentGame'])
    ->post('rozlos/game/{gameId}/update', [TournamentController::class, 'updateTournamentGame'])
    ->post('rozlos/game/{gameId}/delete', [TournamentController::class, 'deleteTournamentGame'])
    ->post('rozlos/game/{gameId}/move/{direction}', [TournamentController::class, 'moveTournamentGame'])
    ->post('progress', [TournamentController::class, 'progress'])
    ->post('progression/{type}/{progressionId}/undo', [TournamentController::class, 'undoProgression'])
    ->post('progression/{type}/{progressionId}/team', [TournamentController::class, 'setProgressionTeam'])
    ->group('play')
    ->get('', [TournamentController::class, 'play'])->name('tournament-play')
    ->get('list', [TournamentController::class, 'playList'])->name('tournament-play-list')
    ->group('{gameId}')
    ->get('', [TournamentController::class, 'play'])->name('tournament-play-game')
    ->post('', [TournamentController::class, 'playProcess'])
    ->get('results', [TournamentController::class, 'playResults'])
    ->post('results', [TournamentController::class, 'updateTournamentGameResults'])
    ->post('bonus', [TournamentController::class, 'updateBonusScore'])
    ->post('reset', [TournamentController::class, 'resetGame']);

$this->group('api/tournament')
    ->get('/', [Tournaments::class, 'getAll'])
    ->get('/{id}', [Tournaments::class, 'get'])
    ->post('/sync', [Tournaments::class, 'sync'])
    ->post('/{id}/sync/games', [Tournaments::class, 'syncGames'])
    ->post('/{id}/recalc', [Tournaments::class, 'recalculatePoints']);

$this->group('settings/tournament')
    ->get('', [SettingsController::class, 'tournaments'])
    ->name('settings-tournament')
    ->post('', [SettingsController::class, 'saveTournament']);
