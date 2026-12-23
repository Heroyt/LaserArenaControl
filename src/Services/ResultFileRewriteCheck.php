<?php

declare(strict_types=1);

namespace App\Services;

use App\GameModels\Game\Game;
use Dibi\Exception;
use Lsr\Db\DB;

/**
 * The console sometimes writes a finished result file again after a second download that lost a pack: the vest's PACK
 * row stays, its results (PACKX, PACKY, its HITS row and column) are gone, and the score, hits, deaths and rank of
 * the others drop by what they had with that vest. Importing that version would replace the lost player's results
 * with zeros.
 *
 * Such a version is a pure loss when it has results for fewer vests, none new, and for every other vest the same
 * shots and the same hits among them. Shots the file does not give are unknown, and unknown is never the same.
 *
 * The matrix is read from the file here, its columns being the vests with results. A result parser that counts them
 * by the PACK rows stores shifted hits from a file with a PACK row without results; a stored game is compared both
 * ways.
 *
 * The imported game of a preliminary version (written from live counting, with no shots for anybody) is always
 * replaced: the real result follows it, with or without the lost pack.
 */
readonly class ResultFileRewriteCheck
{
    /**
     * The vests whose results the imported game of this file would lose by importing the parsed version, when the
     * version is a pure loss. Empty when the version is to be imported.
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

        $file = $content();
        // [vest, score, shots, ...]
        preg_match_all('/^\s*PACKX\{\s*(\d+)\s*,[^,}]*,\s*([^,}]*?)\s*,/m', $file, $matches);
        $vests = array_map(intval(...), $matches[1]);
        if ($vests === [] || count(array_unique($vests)) !== count($vests)) {
            return [];
        }
        $fileShots = array_combine($vests, $matches[2]);

        /** @var array<int, int> $shots Shots of the stored players that have any result, by vest */
        $shots = [];
        $rows = DB::select($system . '_players', '[vest], [score], [shots], [hits], [deaths], [position]')
            ->where('%n = %i', $game::getPrimaryKey(), $storedId)
            ->fetchAll(cache: false);
        foreach ($rows as $row) {
            if (
                (int) $row->score !== 0 || (int) $row->shots !== 0 || (int) $row->hits !== 0
                || (int) $row->deaths !== 0 || (int) $row->position !== 0
            ) {
                $shots[(int) $row->vest] = (int) $row->shots;
            }
        }

        $lost = array_values(array_diff(array_keys($shots), $vests));
        // Nothing missing, a vest the stored game did not have, or a preliminary stored version
        if ($lost === [] || array_diff($vests, array_keys($shots)) !== [] || array_sum($shots) === 0) {
            return [];
        }

        foreach ($fileShots as $vest => $value) {
            if ( ! ctype_digit($value) || (int) $value !== $shots[$vest]) {
                return [];
            }
        }
        preg_match_all('/^\s*PACK\{\s*(\d+)\s*,/m', $file, $packs);
        $stored = $this->storedHits($system, $game::getPrimaryKey(), (int) $storedId);
        if ( ! $this->sameHits($file, $vests, array_map(intval(...), $packs[1]), $shots, $stored)) {
            return [];
        }

        return $lost;
    }

    /**
     * Whether the hits among the vests of the file are the stored ones, cell by cell.
     *
     * @param list<int> $vests The vests with results in the file, in the order of the columns of its HITS rows
     * @param list<int> $packs The vests of the PACK rows, in their order
     * @param array<int, int> $results The vests the stored game has results for, as keys
     * @param array<int, array<int, int>> $stored
     */
    private function sameHits(string $file, array $vests, array $packs, array $results, array $stored): bool {
        preg_match_all('/^\s*HITS\{\s*(\d+)\s*,([^}]*)\}/m', $file, $rows, PREG_SET_ORDER);
        $hits = [];
        foreach ($rows as $row) {
            $counts = array_map(intval(...), explode(',', $row[2]));
            if (count($counts) !== count($vests)) {
                return false;
            }
            $hits[(int) $row[1]] = array_combine($vests, $counts);
        }

        // The column of the file that belongs to each stored target: its own
        if ($this->matches($hits, $stored, $vests, array_combine($vests, $vests))) {
            return true;
        }
        // Or, stored by a parser that counts columns by the PACK rows, the column of the vest with results at its place
        $columns = array_values(array_filter($packs, static fn (int $vest): bool => isset($results[$vest])));
        $shifted = [];
        foreach ($packs as $place => $target) {
            $shifted[$target] = $columns[$place] ?? null;
        }

        return $this->matches($hits, $stored, $vests, $shifted);
    }

    /**
     * @param array<int, array<int, int>> $hits Hits of the file by shooter and target
     * @param array<int, array<int, int>> $stored Stored hits by shooter and target
     * @param list<int> $vests
     * @param array<int, int|null> $columns Stored target => the target of the file it must equal, null for none
     */
    private function matches(array $hits, array $stored, array $vests, array $columns): bool {
        foreach ($vests as $shooter) {
            foreach ($columns as $target => $column) {
                // A column of a lost vest is not in the file: nothing to compare with
                if ($column !== null && ! in_array($column, $vests, true)) {
                    continue;
                }
                $expected = $column === null ? 0 : $hits[$shooter][$column] ?? 0;
                if (($stored[$shooter][$target] ?? 0) !== $expected) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @return array<int, array<int, int>> Stored hits by the vests of the shooter and the target
     * @throws Exception
     */
    private function storedHits(string $system, string $gameKey, int $gameId): array {
        $rows = DB::query(
            'SELECT [s.vest] AS [shooter], [t.vest] AS [target], [h.count] AS [hits] FROM %n [h]
             JOIN %n [s] ON [s.id_player] = [h.id_player] JOIN %n [t] ON [t.id_player] = [h.id_target]
             WHERE %n = %i',
            $system . '_hits',
            $system . '_players',
            $system . '_players',
            's.' . $gameKey,
            $gameId,
        )->fetchAll();
        $hits = [];
        foreach ($rows as $row) {
            $hits[(int) $row->shooter][(int) $row->target] = (int) $row->hits;
        }

        return $hits;
    }
}
