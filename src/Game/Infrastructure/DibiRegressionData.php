<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use App\Game\Application\Query\RegressionData;
use App\Game\Application\Query\RegressionSample;
use App\Game\Application\Query\RegressionValue;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\GameType;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\Legacy\LegacyRow;

/**
 * The legacy view `vEvo5RegressionData`, grouped as its readers group it, over the unified tables, without the team
 * samples of games in which players change colour.
 */
final readonly class DibiRegressionData implements RegressionData
{
    public function __construct(private Connection $db) {
    }

    public function samples(RegressionValue $value, GameType $type, ?int $modeNumber = null): array {
        $conditions = [$modeNumber === null ? ['[mode.rankable] = 1'] : ['[mode.id_mode] = %i', $modeNumber]];
        if ($type === GameType::Team) {
            $conditions[] = self::teamMates();
        }
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT AVG(%n) AS [value], [t.size] AS [teammates], [e.size] AS [enemies],
                    TIMESTAMPDIFF(MINUTE, [g.start], [g.end]) AS [game_length]
             FROM (SELECT [id], [system], [start], [end], [mode_code], [mode_name],
                          COALESCE(JSON_VALUE([meta], %s), [game_type]) AS [game_type] FROM [games]) [g]
             LEFT JOIN [game_legacy_modes] [m] ON [m.game_id] = [g.id]
             LEFT JOIN [game_settings_evo5] [s] ON [s.game_id] = [g.id]
             JOIN [game_modes] [mode] ON [mode.id_mode] = COALESCE([m.mode_id], IF([g.game_type] = %s, 1, 2))
             JOIN [game_players] [p] ON [p.game_id] = [g.id]
             JOIN (SELECT [team_id], COUNT(*) AS [size] FROM [game_players] WHERE [team_id] IS NOT NULL GROUP BY [team_id]) [t]
                  ON [t.team_id] = [p.team_id]
             JOIN (SELECT [game_id], [team_id], COUNT(*) AS [size] FROM [game_players] GROUP BY [game_id], [team_id]) [e]
                  ON [e.game_id] = [g.id] AND [e.team_id] <> [p.team_id]
             WHERE [g.system] = %s AND [g.end] IS NOT NULL AND [g.game_type] = %s AND %and
             GROUP BY [g.id], [e.size], [t.size]',
            'p.' . $value->value,
            '$.legacy.gameType',
            GameType::Team->value,
            System::Evo5->value,
            $type->value,
            $conditions,
        );

        return array_map(static fn (LegacyRow $row): RegressionSample => new RegressionSample(
            value     : $row->float('value'),
            teammates : $row->int('teammates'),
            enemies   : $row->int('enemies'),
            gameLength: $row->int('game_length'),
        ), $rows);
    }

    /**
     * {@see Game::hasTeamMates()} for a team game, in SQL: the switches of the result file say that players change
     * colour; else the base mode, and without one the title. Such a game's colours are no teams to fit a model on.
     *
     * @return list<mixed>
     */
    private static function teamMates(): array {
        return [
            'NOT (COALESCE([s.switch_on], 0) OR COALESCE([s.zombie_on], 0)
                  OR IF([g.mode_code] IS NULL, COALESCE([g.mode_name] REGEXP %s, 0), [g.mode_code] IN %in))',
            // The library's pattern without its delimiters and flags; the column's collation ignores case
            (string) preg_replace('~^/(.*)/[a-z]*$~', '$1', Game::COLOUR_CHANGING_TITLE),
            Game::COLOUR_CHANGING_MODES,
        ];
    }
}
