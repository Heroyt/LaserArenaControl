<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use App\Competition\Models\Game as TournamentGame;
use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameSort;
use DateTimeImmutable;
use Lsr\LgDomain\Game\System;

/**
 * A {@see GameFilter} and an order as dibi arguments over `games`, which the query calls `g`.
 */
final readonly class GameFilterSql
{
    /** @param list<string> $systems The systems the arena supports: games of others are not listed */
    public function __construct(private array $systems) {
    }

    /** @return non-empty-list<list<mixed>> For `%and` */
    public function conditions(GameFilter $filter): array {
        $systems = $this->systems;
        if ($filter->systems !== null) {
            $systems = array_values(array_intersect($systems, array_map(static fn (System $system): string => $system->value, $filter->systems)));
        }
        $conditions = [['[g.system] IN %in', $systems]];
        // Ranges of the column, not DATE(start): they use its index
        if ($filter->from !== null) {
            $conditions[] = ['[g.start] >= %dt', DateTimeImmutable::createFromInterface($filter->from)->setTime(0, 0)];
        }
        if ($filter->to !== null) {
            $conditions[] = ['[g.start] < %dt', DateTimeImmutable::createFromInterface($filter->to)->setTime(0, 0)->modify('+1 day')];
        }
        if ($filter->finished) {
            $conditions[] = ['[g.end] IS NOT NULL'];
        }
        if ($filter->codes !== null) {
            $conditions[] = ['[g.code] IN %in', $filter->codes];
        }
        if ($filter->groupId !== null) {
            $conditions[] = ['[g.group_id] = %i', $filter->groupId];
        }
        if ($filter->groupIds !== null) {
            $conditions[] = ['[g.group_id] IN %in', $filter->groupIds];
        }
        if ($filter->type !== null) {
            $conditions[] = ['[g.game_type] = %s', $filter->type->value];
        }
        if ($filter->modeNumbers !== null) {
            $conditions[] = [
                'EXISTS (SELECT 1 FROM [game_legacy_modes] [fm] WHERE [fm.game_id] = [g.id] AND [fm.mode_id] IN %in)',
                $filter->modeNumbers,
            ];
        }
        if ($filter->rankable !== null) {
            $rankable = 'EXISTS (SELECT 1 FROM [game_legacy_modes] [rm] JOIN [game_modes] [mode] ON [mode.id_mode] = [rm.mode_id]
                 WHERE [rm.game_id] = [g.id] AND [mode.rankable] = %i)';
            if ($filter->orWithoutMode) {
                $rankable = '(' . $rankable . ' OR NOT EXISTS (SELECT 1 FROM [game_legacy_modes] [nm] WHERE [nm.game_id] = [g.id]))';
            }
            $conditions[] = [$rankable, (int) $filter->rankable];
        }
        if ($filter->synced !== null) {
            $conditions[] = [$filter->synced ? '[g.synced_at] IS NOT NULL' : '[g.synced_at] IS NULL'];
        }
        if ($filter->inTournament !== null) {
            $conditions[] = [
                ($filter->inTournament ? '' : 'NOT ') . 'EXISTS (SELECT 1 FROM %n [match] WHERE [match.code] = [g.code])',
                TournamentGame::TABLE,
            ];
        }
        if ($filter->tournamentId !== null) {
            // IN, not EXISTS: the matches of the tournament are read first and the games by their code
            $conditions[] = [
                '[g.code] IN (SELECT [match.code] FROM %n [match] WHERE [match.id_tournament] = %i)',
                TournamentGame::TABLE,
                $filter->tournamentId,
            ];
        }

        return $conditions;
    }

    /** @return array<string,'ASC'|'DESC'> For `%by` */
    public function order(GameSort $sort, bool $descending): array {
        $direction = $descending ? 'DESC' : 'ASC';
        $order = ['g.' . $sort->value => $direction];
        $order['g.id'] = $direction;

        return $order;
    }
}
