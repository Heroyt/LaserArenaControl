<?php

declare(strict_types=1);

namespace App\Game\Application\LegacyFormat;

use App\Arena\Tables\Models\Table;
use App\Competition\Models\Game as TournamentGame;
use App\Competition\Models\Player as TournamentPlayer;
use App\Competition\Models\Team as TournamentTeam;
use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameReader;
use App\Game\Application\Query\LegacyLookup;
use App\Game\Application\Query\StoredGame;
use App\GameModels\Game\Lasermaxx\Game as LegacyGame;
use App\GameModels\Tools\Lasermaxx\RegressionStatCalculator;
use App\Models\Auth\Player as User;
use App\Models\BaseModel;
use App\Models\GameGroup;
use App\Models\MusicMode;
use Lsr\Helpers\Tools\Strings;

/**
 * Stored games of the unified tables in the JSON of the legacy models, for those who still read that format: LaserLiga's
 * v1 API and LAC's own API. Give the result to the application's serializer.
 *
 * Whatever the number of games, what LAC keeps beside them is read once; a game mode and the games of a group are read
 * once per mode and per group.
 */
final readonly class LegacyGameData
{
    public function __construct(
        private LegacyLookup             $lookup,
        private GameReader               $reader,
        private RegressionStatCalculator $regression,
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function of(StoredGame $game): array {
        return $this->ofAll([$game])[0];
    }

    /**
     * @param list<StoredGame> $games
     * @param array<int,list<int>> $assigned Vests of the entries that got their account for this very message, by game id
     *
     * @return list<array<string,mixed>> In the order of the games, as the legacy models loaded from the database: players of
     *                                   one name in one team are one entry
     */
    public function ofAll(array $games, array $assigned = []): array {
        return $this->build($games, true, $assigned);
    }

    /**
     * The games right after their import, as the legacy import sent them: every vest listed, and what the parser read
     * ({@see SentAtImport}).
     *
     * @param list<StoredGame> $games
     * @param array<string,LegacyGame<*, *>> $parsed The games as the parser read them, by code
     *
     * @return list<array<string,mixed>> In the order of the games
     */
    public function ofImported(array $games, array $parsed): array {
        $atImport = new SentAtImport();
        $data = [];
        foreach ($this->build($games, false, []) as $index => $game) {
            $data[] = $atImport->apply($game, $parsed[$games[$index]->game->code]);
        }

        return $data;
    }

    /**
     * @param list<StoredGame> $games
     * @param array<int,list<int>> $assigned
     *
     * @return list<array<string,mixed>>
     */
    private function build(array $games, bool $linkPlayers, array $assigned): array {
        if ($games === []) {
            return [];
        }
        $context = $this->context($games);
        // Of this call only: the arena's models change as it plays
        $json = new LegacyGameJson($this->regression);

        return array_map(
            static fn (StoredGame $game): array => $json->build($game, $context, $linkPlayers, $assigned[(int) $game->game->id] ?? []),
            $games,
        );
    }

    /**
     * Which vests each player entry of the game stands for: the legacy game had one for all players of a name in a team.
     *
     * @return array<int,non-empty-list<int>> By the entry's vest (the first of them)
     */
    public function entries(StoredGame $game): array {
        // The legacy ids put the players and the teams in their legacy order, and give a team back the colour it lost
        return new LegacyGameJson($this->regression)->entries($game, $this->legacyIds([$game]));
    }

    /**
     * @param non-empty-list<StoredGame> $games
     */
    private function context(array $games): LegacyContext {
        $codes = $userIds = $tournamentPlayers = $tournamentTeams = $music = $groups = [];
        foreach ($games as $stored) {
            $game = $stored->game;
            $codes[] = $game->code;
            if ($game->musicId !== null) {
                $music[$game->musicId] = $game->musicId;
            }
            if ($game->groupId !== null) {
                $groups[$game->groupId] = $game->groupId;
            }
            foreach ($game->teams() as $team) {
                if ($team->tournamentTeamId !== null) {
                    $tournamentTeams[$team->tournamentTeamId] = $team->tournamentTeamId;
                }
            }
            foreach ($game->players() as $player) {
                if ($player->userId !== null) {
                    $userIds[$player->userId] = $player->userId;
                }
                if ($player->tournamentPlayerId !== null) {
                    $tournamentPlayers[$player->tournamentPlayerId] = $player->tournamentPlayerId;
                }
            }
        }

        $matches = [];
        foreach (TournamentGame::query()->where('[code] IN %in', $codes)->orderBy('[id_game]')->get() as $match) {
            $matches[(string) $match->code] ??= $match;
        }

        $tables = [];
        $tableIds = $this->lookup->tableIds($codes);
        $tableModels = $this->models(Table::class, array_values($tableIds));
        foreach ($tableIds as $code => $id) {
            if (isset($tableModels[$id])) {
                $tables[$code] = $tableModels[$id];
            }
        }

        $groupModels = $this->models(GameGroup::class, array_values($groups));
        $groupGames = [];
        foreach (array_keys($groupModels) as $groupId) {
            $groupGames[$groupId] = $this->reader->find(new GameFilter(finished: true, groupId: $groupId));
        }

        $legacyIds = $this->legacyIds([...$games, ...array_merge(...array_values($groupGames))]);
        $groupSkills = [];
        foreach ($groupGames as $groupId => $list) {
            $groupSkills[$groupId] = self::groupSkills($list, $legacyIds);
        }

        return new LegacyContext(
            $legacyIds,
            $tables,
            $matches,
            $this->models(TournamentPlayer::class, array_values($tournamentPlayers)),
            $this->models(TournamentTeam::class, array_values($tournamentTeams)),
            $this->models(User::class, array_values($userIds)),
            $this->models(MusicMode::class, array_values($music)),
            $groupModels,
            $groupSkills,
        );
    }

    /**
     * @param list<StoredGame> $games
     *
     * @return array{game:array<int,int>,team:array<int,int>,player:array<int,int>}
     */
    private function legacyIds(array $games): array {
        $gameIds = $teamIds = $playerIds = [];
        foreach ($games as $stored) {
            $gameIds[] = (int) $stored->game->id;
            foreach ($stored->game->teams() as $team) {
                $teamIds[] = (int) $team->id;
            }
            foreach ($stored->game->players() as $player) {
                $playerIds[] = (int) $player->id;
            }
        }

        return $this->lookup->legacyIds($gameIds, $teamIds, $playerIds);
    }

    /**
     * The average skill of each player name over the games of a group, as `GameGroup` counted it: per game one player of a
     * name, the first of the teams' players; players without a team are not counted.
     *
     * @param list<StoredGame> $games
     * @param array{game:array<int,int>,team:array<int,int>,player:array<int,int>} $legacyIds
     *
     * @return array<string,int> By the name without accents
     */
    private static function groupSkills(array $games, array $legacyIds): array {
        $skills = [];
        foreach ($games as $stored) {
            $roster = LegacyRoster::of($stored->game, $legacyIds);
            $counted = [];
            foreach ($roster->teams as $team) {
                foreach ($roster->players as $player) {
                    if ($player->team !== $team) {
                        continue;
                    }
                    $name = Strings::toAscii($player->player->name);
                    if ( ! isset($counted[$name])) {
                        $counted[$name] = true;
                        $skills[$name][] = $player->player->skill;
                    }
                }
            }
        }

        return array_map(static fn (array $values): int => (int) round(array_sum($values) / count($values)), $skills);
    }

    /**
     * @template T of BaseModel
     *
     * @param class-string<T> $class
     * @param list<int> $ids
     *
     * @return array<int,T> Those that exist, by id
     */
    private function models(string $class, array $ids): array {
        if ($ids === []) {
            return [];
        }
        $models = [];
        foreach ($class::query()->where('%n IN %in', $class::getPrimaryKey(), $ids)->get() as $model) {
            $models[(int) $model->id] = $model;
        }

        return $models;
    }
}
