<?php

declare(strict_types=1);

namespace App\Models\Group;

use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameReader;
use App\Game\Application\Query\GameSort;
use App\Game\Application\Query\StoredGame;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\GameModes\AbstractMode;
use Lsr\Helpers\Tools\Strings;
use Lsr\Lg\Results\Enums\GameModeType;

/**
 * The players and teams of groups of games from the unified tables, added up as `GameGroup::loadPlayersAndTeams()`
 * adds up the legacy games. One read for any number of groups.
 */
final class StoredGroupPlayers
{
    public function __construct(private readonly GameReader $games) {
    }

    /**
     * @param list<int> $groupIds
     *
     * @return array<int, array{0:array<string,Player>,1:array<string,Team>}> By group id; a group without a finished
     *                                                                      game has no entry
     */
    public function load(array $groupIds): array {
        $games = $this->games->find(new GameFilter(finished: true, groupIds: $groupIds), GameSort::Id, descending: false);
        // The order of the legacy games: system by system, then as they were stored. Which spelling of a name and
        // which name of a team wins follows from it. The sort is stable: the ids stay in order within a system.
        $systems = array_flip(array_values(GameFactory::getSupportedSystems()));
        usort(
            $games,
            static fn (StoredGame $a, StoredGame $b): int => $systems[$a->game->system->value] <=> $systems[$b->game->system->value],
        );

        $players = [];
        $teams = [];
        $modes = [];
        foreach ($games as $stored) {
            $game = $stored->game;
            $group = (int) $game->groupId;
            $key = $game->system->value . '/' . $stored->modeNumber . '/' . $game->type->value . '/' . $game->modeName;
            if ( ! array_key_exists($key, $modes)) {
                $modes[$key] = self::mode($stored);
            }
            $teams[$group] ??= [];
            $players[$group] ??= [];
            foreach ($game->teams() as $team) {
                $inTeam = [];
                $names = [];
                foreach ($team->players() as $player) {
                    $asciiName = Strings::toAscii($player->name);
                    $names[] = $asciiName;
                    $total = $players[$group][$asciiName] ?? null;
                    if ($total === null) {
                        $total = new Player(
                            $asciiName,
                            new FirstPlayer($player->id, $player->name, $player->skill, $player->vest),
                        );
                        $total->name = $player->name;
                        $players[$group][$asciiName] = $total;
                    }
                    $inTeam[$asciiName] ??= $total;
                    $total->addResult(
                        $player->name,
                        $player->skill,
                        $player->accuracy,
                        $player->score,
                        $player->hits,
                        $player->deaths,
                        $player->shots,
                        $player->vest,
                        $game->code,
                        $modes[$key],
                    );
                }
                $id = Team::idOf($names);
                $teams[$group][$id] ??= new Team($id, $team->name, $game->system->value);
                $teams[$group][$id]->name = $team->name;
                $teams[$group][$id]->addColor($team->color ?? 0);
                $teams[$group][$id]->addPlayer(...array_values($inTeam));
            }
        }

        $loaded = [];
        foreach ($players as $group => $groupPlayers) {
            $loaded[$group] = [Player::ranked($groupPlayers), $teams[$group]];
        }
        return $loaded;
    }

    /** The mode a legacy game would load: by its number, else by its title, else the default of its type. */
    private static function mode(StoredGame $stored): AbstractMode {
        $system = $stored->game->system->value;
        if ($stored->modeNumber !== null) {
            $mode = GameModeFactory::getById($stored->modeNumber, ['system' => $system]);
            if ($mode !== null) {
                return $mode;
            }
        }
        $type = GameModeType::from($stored->game->type->value);
        if ($stored->game->modeName !== null) {
            return GameModeFactory::find($stored->game->modeName, $type, $system);
        }
        return GameModeFactory::findModeObject($system, null, $type);
    }
}
