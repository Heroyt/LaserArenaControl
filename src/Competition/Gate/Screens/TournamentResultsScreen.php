<?php

declare(strict_types=1);

namespace App\Competition\Gate\Screens;

use App\Competition\Models\Game;
use App\Competition\Models\Team;
use App\Competition\Models\Tournament;
use App\Gate\Screens\GateScreen;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

class TournamentResultsScreen extends GateScreen
{
    private Tournament $tournament;

    /**
     * @inheritDoc
     */
    public static function getName(): string {
        return lang('Výsledky turnaje', domain: 'gate', context: 'screens');
    }

    /**
     * @inheritDoc
     */
    public static function getDiKey(): string {
        return 'gate.tournament.results';
    }

    /**
     * @inheritDoc
     */
    public function run(): ResponseInterface {
        $tournament = $this->getTournament();
        $teams = $tournament->teams;
        usort(
            $teams,
            static function (Team $a, Team $b) {
                $diff = $b->points - $a->points;
                if ($diff !== 0) {
                    return $diff;
                }
                return $b->score - $a->score;
            },
        );

        return $this
            ->view(
                'competition/gate',
                [
                    'tournament' => $tournament,
                    'games'      => $tournament->getGames(),
                    'teams'      => $teams,
                    'addJs'      => ['modules/tournament/gate.js'],
                    'addCss'     => ['modules/tournament/gate.css'],
                ],
            );
    }

    /**
     * The tournament set on the screen, the one the request asks for, or else the one with the latest match. Looked up
     * each time: a worker keeps the screen for every request.
     */
    public function getTournament(): Tournament {
        return $this->tournament
            ?? $this->params['tournament']
            ?? Game::query()->orderBy('start')->desc()->first()->tournament
            ?? throw new RuntimeException('Cannot find last active tournament');
    }

    public function setTournament(Tournament $tournament): TournamentResultsScreen {
        $this->tournament = $tournament;
        return $this;
    }
}
