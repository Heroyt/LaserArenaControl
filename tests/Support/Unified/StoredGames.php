<?php

declare(strict_types=1);

namespace Tests\Support\Unified;

use App\Arena\Tables\Services\TableGameLinks;
use App\Competition\Models\Game as TournamentGame;
use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameReader;
use App\Models\GameGroup;
use Lsr\Core\App;
use Lsr\Db\DB;
use Lsr\LgDomain\Db\DibiGameSnapshots;
use Lsr\LgDomain\Db\GameRows;
use RuntimeException;

/**
 * Every field of the games in the unified tables, without what differs between two imports of the same files by nature:
 * ids and codes. Groups are told by their name, hits and players by the vests, teams by their colours.
 */
final class StoredGames
{
    /**
     * @return array<string,array<string,mixed>> By system and start
     */
    public static function all(GameFilter $filter = new GameFilter()): array {
        $reader = App::getServiceByType(GameReader::class);
        $snapshots = App::getServiceByType(DibiGameSnapshots::class);
        if ($reader === null || $snapshots === null) {
            throw new RuntimeException('The read services are not registered.');
        }
        $groups = DB::select(GameGroup::TABLE, '[id_group], [name]')->fetchPairs('id_group', 'name', false);
        $tables = DB::select(TableGameLinks::TABLE, '[code], [id_table]')->fetchPairs('code', 'id_table', false);
        $matches = DB::select(TournamentGame::TABLE, '[code], [id_game]')
            ->where('[code] IS NOT NULL')
            ->fetchPairs('code', 'id_game', false);

        $games = [];
        foreach ($reader->find($filter) as $stored) {
            $game = $stored->game;
            $values = GameRows::gameValues($game);
            unset($values['code']);
            $values['meta'] = $game->meta;
            $values['group_id'] = $game->groupId === null ? null : $groups[$game->groupId] ?? 'a group that does not exist';

            $teams = [];
            foreach ($game->teams() as $team) {
                $teams[(string) $team->color] = GameRows::teamValues($team);
            }
            ksort($teams);
            $players = [];
            foreach ($game->players() as $player) {
                $hits = [];
                foreach ($player->hitsOnPlayers() as $hit) {
                    $hits[$hit->target->vest] = $hit->count;
                }
                ksort($hits);
                $players[$player->vest] = GameRows::playerValues($player)
                    + ['team' => $player->team?->color, 'roster' => $player->rosterMemberId, 'hitsOn' => $hits]
                    + ['stats' => GameRows::statsValues($player->stats)];
            }
            ksort($players);

            $snapshot = $snapshots->find((int) $game->id);
            $key = $game->system->value . ' ' . $game->start->format('Y-m-d H:i:s');
            if (isset($games[$key])) {
                throw new RuntimeException('Two games started at ' . $key);
            }
            $games[$key] = $values + [
                'mode_number' => $stored->modeNumber,
                'settings'    => GameRows::settingsValues($game->settings),
                'teams'       => $teams,
                'players'     => $players,
                'snapshot'    => $snapshot === null ? null : [
                    'manual'      => $snapshot->manual,
                    'rankable'    => $snapshot->rankable,
                    'differences' => array_map(get_object_vars(...), $snapshot->differences),
                ] + $snapshot->snapshot->toArray(),
                'table' => $tables[$game->code] ?? null,
                'match' => $matches[$game->code] ?? null,
            ];
        }
        ksort($games);

        return $games;
    }

    /**
     * The values that differ, one line each.
     *
     * @param array<array-key,mixed> $expected
     * @param array<array-key,mixed> $actual
     *
     * @return list<string> `path: expected → actual`
     */
    public static function differences(array $expected, array $actual, string $path = ''): array {
        $differences = [];
        foreach ($expected + $actual as $key => $_) {
            $at = $path === '' ? (string) $key : $path . '.' . $key;
            $a = $expected[$key] ?? null;
            $b = $actual[$key] ?? null;
            if (is_array($a) && is_array($b)) {
                array_push($differences, ...self::differences($a, $b, $at));
            } elseif ($a !== $b || array_key_exists($key, $expected) !== array_key_exists($key, $actual)) {
                $differences[] = $at . ': ' . json_encode($a) . ' → ' . json_encode($b);
            }
        }

        return $differences;
    }
}
