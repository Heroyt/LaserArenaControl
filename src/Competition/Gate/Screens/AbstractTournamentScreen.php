<?php

declare(strict_types=1);

namespace App\Competition\Gate\Screens;

use App\Competition\Models\Game;
use App\Competition\Models\Player as TournamentPlayer;
use App\Competition\Models\Team;
use App\Competition\Models\Tournament;
use App\Competition\Services\EntrantNumbers;
use App\Gate\Screens\GateScreen;
use Lsr\Core\Templating\Latte;
use RuntimeException;

abstract class AbstractTournamentScreen extends GateScreen
{
    private Tournament $tournament;

    public function __construct(
        Latte                           $latte,
        private readonly EntrantNumbers $entrantNumbers,
    ) {
        parent::__construct($latte);
    }

    public static function getGroup(): string {
        return lang('Turnaj', domain: 'gate', context: 'screens.groups');
    }

    public function getTournament(): Tournament {
        if ( ! isset($this->tournament)) {
            if (isset($this->params['tournament'])) {
                $this->tournament = $this->params['tournament'];
            } else {
                $lastTournament = Game::query()->orderBy('start')->desc()->first()?->tournament;
                if ( ! isset($lastTournament)) {
                    throw new RuntimeException('Cannot find last active tournament');
                }
                $this->tournament = $lastTournament;
            }
        }
        return $this->tournament;
    }

    public function setTournament(Tournament $tournament): static {
        $this->tournament = $tournament;
        return $this;
    }

    /**
     * @return Team[]
     */
    protected function getTeamsSorted(Tournament $tournament): array {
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

        return $teams;
    }

    /**
     * @param 'skill'|'accuracy'|'shots'|'hitsOwn' $metric
     *
     * @return array<int,array{player:TournamentPlayer,value:int|float}>
     */
    protected function getTopPlayers(Tournament $tournament, string $metric, int $limit = 12): array {
        $playerIds = $this->getTournamentPlayerIds($tournament);
        if ($playerIds === []) {
            return [];
        }

        $values = $this->entrantNumbers->ranked($tournament, $playerIds, [$metric])[$metric];

        $players = [];
        foreach (array_slice($values, 0, $limit, true) as $playerId => $value) {
            $players[] = [
                'player' => TournamentPlayer::get((int)$playerId),
                'value' => $value,
            ];
        }

        return $players;
    }

    /**
     * @return list<int>
     */
    private function getTournamentPlayerIds(Tournament $tournament): array {
        $playerIds = [];
        foreach ($tournament->players as $player) {
            if (isset($player->id)) {
                $playerIds[] = $player->id;
            }
        }

        return $playerIds;
    }
}
