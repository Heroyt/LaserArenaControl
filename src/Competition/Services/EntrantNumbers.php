<?php

declare(strict_types=1);

namespace App\Competition\Services;

use App\Competition\Models\Tournament;
use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameStatistics;
use App\Game\Application\UnifiedGamesSwitch;
use App\GameModels\Game\Lasermaxx\Evo5\Player as Evo5Player;
use App\GameModels\Game\Lasermaxx\Evo6\Player as Evo6Player;
use Lsr\Db\DB;

/**
 * The numbers the entrants of a tournament are ranked by, over their games of both systems: the average skill, the best
 * accuracy, the sum of shots and of hits of team mates.
 *
 * @phpstan-type Metric 'skill'|'accuracy'|'shots'|'hitsOwn'
 */
final readonly class EntrantNumbers
{
    private const array COLUMNS = ['skill' => 'skill', 'accuracy' => 'accuracy', 'shots' => 'shots', 'hitsOwn' => 'hits_own'];

    public function __construct(
        private UnifiedGamesSwitch $unified,
        private GameStatistics     $statistics,
    ) {
    }

    /**
     * One query with the unified tables, two for each metric with the legacy ones.
     *
     * @param list<int> $playerIds
     * @param list<Metric> $metrics
     *
     * @return array<string,array<int,int|float>> By metric: the value by entrant, the highest first. Of equal values
     *                                            the entrant who played EVO-5 comes first, then the lower id.
     */
    public function ranked(Tournament $tournament, array $playerIds, array $metrics): array {
        if ($playerIds === []) {
            return array_fill_keys($metrics, []);
        }
        // Per system and entrant, in the order they are added up in
        $rows = $this->unified->enabled ? $this->unifiedRows($playerIds) : null;

        $ranked = [];
        foreach ($metrics as $metric) {
            $values = [];
            $games = [];
            foreach ($rows ?? $this->legacyRows($tournament, $playerIds, $metric) as $row) {
                $id = $row['player'];
                $value = $values[$id] ?? 0;
                $games[$id] = ($games[$id] ?? 0) + $row['games'];
                $values[$id] = $metric === 'accuracy' ? max($value, $row[$metric]) : $value + $row[$metric];
            }
            if ($metric === 'skill') {
                foreach ($values as $id => $sum) {
                    $values[$id] = $sum / max(1, $games[$id]);
                }
            }
            arsort($values);
            $ranked[$metric] = $values;
        }

        return $ranked;
    }

    /**
     * @param list<int> $playerIds
     *
     * @return list<array{player:int,games:int,skill:int,accuracy:int,shots:int,hitsOwn:int}>
     */
    private function unifiedRows(array $playerIds): array {
        $rows = [];
        foreach ($this->statistics->tournamentPlayers(new GameFilter(), $playerIds) as $totals) {
            $rows[] = [
                'player'   => $totals->tournamentPlayerId,
                'games'    => $totals->games,
                'skill'    => $totals->skill,
                'accuracy' => $totals->bestAccuracy,
                'shots'    => $totals->shots,
                'hitsOwn'  => $totals->hitsOwn,
            ];
        }

        return $rows;
    }

    /**
     * @param list<int> $playerIds
     * @param Metric $metric
     *
     * @return list<array<string,int>>
     */
    private function legacyRows(Tournament $tournament, array $playerIds, string $metric): array {
        $aggregate = $metric === 'accuracy' ? 'MAX' : 'SUM';
        $rows = [];
        foreach ([Evo5Player::class, Evo6Player::class] as $player) {
            $found = DB::select(
                $player::TABLE,
                '[id_tournament_player], ' . $aggregate . '([' . self::COLUMNS[$metric] . ']) as [value], COUNT(*) as [count]',
            )
                ->where('[id_tournament_player] IN %in', $playerIds)
                ->groupBy('id_tournament_player')
                ->cacheTags('tournament/' . $tournament->id . '/players/results', $player::TABLE, ...$player::CACHE_TAGS)
                ->fetchAll();
            foreach ($found as $row) {
                $rows[] = [
                    'player' => (int) $row->id_tournament_player,
                    'games'  => (int) $row->count,
                    $metric  => (int) $row->value,
                ];
            }
        }

        return $rows;
    }
}
