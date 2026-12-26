<?php

declare(strict_types=1);

namespace App\Game\Application\LegacyFormat;

use App\Arena\Tables\Models\Table;
use App\Competition\Models\Game as TournamentGame;
use App\Competition\Models\Player as TournamentPlayer;
use App\Competition\Models\Team as TournamentTeam;
use App\Models\Auth\Player as User;
use App\Models\GameGroup;
use App\Models\MusicMode;

/**
 * What LAC keeps beside the unified tables about a batch of games, read once for all of them.
 */
final readonly class LegacyContext
{
    /**
     * @param array{game:array<int,int>,team:array<int,int>,player:array<int,int>} $legacyIds Legacy id by unified id
     * @param array<string,Table> $tables By game code
     * @param array<string,TournamentGame> $tournamentGames By game code
     * @param array<int,TournamentPlayer> $tournamentPlayers By id
     * @param array<int,TournamentTeam> $tournamentTeams By id
     * @param array<int,User> $users By id
     * @param array<int,MusicMode> $music By id
     * @param array<int,GameGroup> $groups By id
     * @param array<int,array<string,int>> $groupSkills The average skill of each player name of a group, by group id and
     *                                                  the name without accents
     */
    public function __construct(
        public array $legacyIds,
        public array $tables,
        public array $tournamentGames,
        public array $tournamentPlayers,
        public array $tournamentTeams,
        public array $users,
        public array $music,
        public array $groups,
        public array $groupSkills,
    ) {
    }
}
