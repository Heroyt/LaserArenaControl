<?php

declare(strict_types=1);

namespace App\Services;

use App\GameModels\Game\Game;
use Dibi\Exception;
use Lsr\Db\DB;

/**
 * The console sometimes writes a finished result file again after a second download that lost a pack: the vest's PACK
 * row stays, its results (PACKX, PACKY, its hits) are gone. Importing that version would replace the player's stored
 * results with zeros.
 */
readonly class ResultFileRewriteCheck
{
    /**
     * The vests whose results the imported game of this file would lose by importing the parsed version, when losing
     * them is all the version changes: it has results for fewer vests, none new, and the same score, shots, hits and
     * deaths for the others. Empty when the version is to be imported.
     *
     * @template G of Game
     * @param G $game The parsed version
     * @param callable(): string $content The file the version was parsed from, read only when there is a game to compare
     *
     * @return list<int>
     * @throws Exception
     */
    public function lostVests(Game $game, string $system, callable $content): array {
        if ($game->start === null || $game->resultsFile === null) {
            return [];
        }
        // The same game as the save looks for, of the same file
        $storedId = DB::select($game::TABLE, $game::getPrimaryKey())
            ->where(
                '(start = %dt OR start = %dt) AND results_file = %s',
                $game->start,
                $game->start->getTimestamp() + ($game->timing->before ?? 20),
                $game->resultsFile,
            )
            ->fetchSingle(false);
        if ($storedId === null) {
            return [];
        }

        preg_match_all('/^\s*PACKX\{\s*(\d+)\s*,/m', $content(), $matches);
        $vests = array_map(intval(...), $matches[1]);
        if ($vests === []) {
            return [];
        }

        /** @var array<int, list<int>> $imported Results of the stored players that have any, by vest */
        $imported = [];
        $rows = DB::select($system . '_players', '[vest], [score], [shots], [hits], [deaths], [position]')
            ->where('%n = %i', $game::getPrimaryKey(), $storedId)
            ->fetchAll(cache: false);
        foreach ($rows as $row) {
            $results = [(int) $row->score, (int) $row->shots, (int) $row->hits, (int) $row->deaths];
            if ($results !== [0, 0, 0, 0] || (int) $row->position !== 0) {
                $imported[(int) $row->vest] = $results;
            }
        }

        $lost = array_values(array_diff(array_keys($imported), $vests));
        if ($lost === [] || array_diff($vests, array_keys($imported)) !== []) {
            return [];
        }
        foreach ($game->players as $player) {
            if (
                in_array($player->vest, $vests, true)
                && [$player->score, $player->shots, $player->hits, $player->deaths] !== $imported[$player->vest]
            ) {
                return [];
            }
        }

        return $lost;
    }
}
