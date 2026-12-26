<?php

declare(strict_types=1);

namespace App\Game\Application\LegacyFormat;

use Lsr\LgDomain\Game\Game;

/**
 * The teams and players of a stored game as the legacy models loaded them: with the legacy ids of a migrated game, in
 * their order, and with the team rows the unified tables do not keep (`meta.legacy` of the migration).
 */
final readonly class LegacyRoster
{
    /**
     * @param array<int,LegacyTeam> $teams By colour, as the legacy game held them: of two rows of one colour the one
     *                                     with the higher id took the place of the other
     * @param list<LegacyPlayer> $players By id. The legacy load asked for no order, and MariaDB answers by id or by vest,
     *                                    as it plans the query: both list the same players in all but re-imported games
     */
    private function __construct(
        public int   $gameId,
        public array $teams,
        public array $players,
    ) {
    }

    /**
     * @param array{game:array<int,int>,team:array<int,int>,player:array<int,int>} $legacyIds Legacy id by unified id
     */
    public static function of(Game $game, array $legacyIds): self {
        // All of a game's ids are legacy ones or none is: a payload must not mix two numberings of players
        $migrated = self::migrated($game, $legacyIds);
        $meta = is_array($game->meta['legacy'] ?? null) ? $game->meta['legacy'] : [];

        /** @var array<int,int> $lostColours By legacy team id */
        $lostColours = [];
        /** @var list<array{legacyId:int,color:int}> $duplicates */
        $duplicates = $meta['duplicateColours'] ?? [];
        foreach ($duplicates as $team) {
            $lostColours[$team['legacyId']] = $team['color'];
        }

        $rows = [];
        $byTeam = [];
        foreach ($game->teams() as $team) {
            $id = (int) ($migrated ? $legacyIds['team'][(int) $team->id] : $team->id);
            $rows[$id] = new LegacyTeam(
                $id,
                $team->color ?? $lostColours[$id] ?? 0,
                $team->name,
                $team->score,
                $team->bonus,
                $team->position,
                $team->tournamentTeamId,
                $team->playerCount(),
            );
            $byTeam[spl_object_id($team)] = $rows[$id];
        }
        /** @var list<array{id_team:int,color:?int,name:?string,score:?int,bonus:?int,position:?int,id_tournament_team?:?int}> $dropped */
        $dropped = $meta['droppedTeams'] ?? [];
        foreach ($dropped as $row) {
            $rows[(int) $row['id_team']] = new LegacyTeam(
                (int) $row['id_team'],
                (int) ($row['color'] ?? 0),
                (string) ($row['name'] ?? ''),
                (int) ($row['score'] ?? 0),
                isset($row['bonus']) ? (int) $row['bonus'] : null,
                (int) ($row['position'] ?? 0),
                isset($row['id_tournament_team']) ? (int) $row['id_tournament_team'] : null,
                0,
            );
        }
        ksort($rows);
        $teams = [];
        foreach ($rows as $row) {
            $teams[$row->color] = $row;
        }

        $players = [];
        foreach ($game->players() as $player) {
            $id = (int) ($migrated ? $legacyIds['player'][(int) $player->id] : $player->id);
            $players[$id] = new LegacyPlayer($id, $player, $player->team === null ? null : $byTeam[spl_object_id($player->team)]);
        }
        ksort($players);

        return new self(
            (int) ($migrated ? $legacyIds['game'][(int) $game->id] : $game->id),
            $teams,
            array_values($players),
        );
    }

    /**
     * @param array{game:array<int,int>,team:array<int,int>,player:array<int,int>} $legacyIds
     */
    private static function migrated(Game $game, array $legacyIds): bool {
        return isset($legacyIds['game'][(int) $game->id])
            && array_all($game->teams(), static fn ($team): bool => isset($legacyIds['team'][(int) $team->id]))
            && array_all($game->players(), static fn ($player): bool => isset($legacyIds['player'][(int) $player->id]));
    }
}
