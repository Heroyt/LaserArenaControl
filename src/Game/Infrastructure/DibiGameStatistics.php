<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameStatistics;
use App\Game\Application\Query\GameTotals;
use App\Game\Application\Query\PlayerPlaces;
use App\Game\Application\Query\PlayerStanding;
use App\Game\Application\Query\PlayerValue;
use App\Game\Application\Query\TournamentPlayerTotals;
use DateTimeImmutable;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\Legacy\LegacyRow;

final readonly class DibiGameStatistics implements GameStatistics
{
    public function __construct(
        private Connection    $db,
        private GameFilterSql $sql,
    ) {
    }

    public function totals(GameFilter $filter): GameTotals {
        $row = QueryRows::fetch(
            $this->db,
            'SELECT COUNT(*) AS [games],
                    COALESCE(SUM((SELECT COUNT(*) FROM [game_players] [p] WHERE [p.game_id] = [g.id])), 0) AS [players],
                    COALESCE(SUM((SELECT COUNT(*) FROM [game_teams] [t] WHERE [t.game_id] = [g.id])), 0) AS [teams]
             FROM [games] [g] WHERE %and',
            $this->sql->conditions($filter),
        )[0];

        return new GameTotals($row->int('games'), $row->int('players'), $row->int('teams'));
    }

    public function top(GameFilter $filter, PlayerValue $value, int $limit = 1, int $minShots = 0): array {
        $conditions = $this->sql->conditions($filter);
        if ($minShots > 0) {
            $conditions[] = ['[p.shots] >= %i', $minShots];
        }
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [p.name], [p.vest], [p.user_id], %n AS [value], [g.id], [g.system], [g.code], [g.start]
             FROM [games] [g] JOIN [game_players] [p] ON [p.game_id] = [g.id]
             WHERE %and ORDER BY [value] DESC, [g.start], [p.id] %lmt',
            'p.' . $value->value,
            $conditions,
            $limit,
        );

        return array_map(static fn (LegacyRow $row): PlayerStanding => new PlayerStanding(
            name  : $row->string('name'),
            vest  : $row->int('vest'),
            userId: $row->intOrNull('user_id'),
            value : $row->int('value'),
            gameId: $row->int('id'),
            system: System::from($row->string('system')),
            code  : $row->string('code'),
            start : new DateTimeImmutable($row->string('start')),
        ), $rows);
    }

    public function places(GameFilter $filter): PlayerPlaces {
        // Grouped in the database: a long period has many players but few different amounts
        $conditions = $this->sql->conditions($filter);
        $parts = $args = [];
        foreach (PlayerValue::cases() as $value) {
            $parts[] = 'SELECT %s AS [value], %n AS [amount], COUNT(*) AS [players]
                FROM [games] [g] JOIN [game_players] [p] ON [p.game_id] = [g.id] WHERE %and GROUP BY [amount]';
            array_push($args, $value->value, 'p.' . $value->value, $conditions);
        }
        $counts = [];
        foreach (QueryRows::fetch($this->db, implode(' UNION ALL ', $parts), ...$args) as $row) {
            $counts[PlayerValue::from($row->string('value'))->value][$row->int('amount')] = $row->int('players');
        }

        return new PlayerPlaces($counts);
    }

    public function musicCounts(GameFilter $filter): array {
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [g.music_id], COUNT(*) AS [count] FROM [games] [g]
             WHERE %and AND [g.music_id] IS NOT NULL GROUP BY [g.music_id] ORDER BY [count] DESC, [g.music_id]',
            $this->sql->conditions($filter),
        );
        $counts = [];
        foreach ($rows as $row) {
            $counts[$row->int('music_id')] = $row->int('count');
        }

        return $counts;
    }

    public function tournamentPlayers(GameFilter $filter, array $tournamentPlayerIds): array {
        if ($tournamentPlayerIds === []) {
            return [];
        }
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [p.tournament_player_id], [p.system], COUNT(*) AS [games], SUM([p.skill]) AS [skill],
                    AVG([p.skill]) AS [average_skill], MAX([p.accuracy]) AS [accuracy], SUM([p.shots]) AS [shots],
                    SUM([p.hits_own]) AS [hits_own]
             FROM [games] [g] JOIN [game_players] [p] ON [p.game_id] = [g.id]
             WHERE %and AND [p.tournament_player_id] IN %in
             GROUP BY [p.system], [p.tournament_player_id]
             ORDER BY [p.system], [p.tournament_player_id]',
            $this->sql->conditions($filter),
            $tournamentPlayerIds,
        );

        return array_map(static fn (LegacyRow $row): TournamentPlayerTotals => new TournamentPlayerTotals(
            tournamentPlayerId: $row->int('tournament_player_id'),
            system            : System::from($row->string('system')),
            games             : $row->int('games'),
            skill             : $row->int('skill'),
            averageSkill      : $row->float('average_skill'),
            bestAccuracy      : $row->int('accuracy'),
            shots             : $row->int('shots'),
            hitsOwn           : $row->int('hits_own'),
        ), $rows);
    }
}
