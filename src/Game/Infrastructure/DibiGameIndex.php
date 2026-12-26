<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameIndex;
use App\Game\Application\Query\GameRow;
use App\Game\Application\Query\GameSort;
use DateTimeImmutable;
use Dibi\Row;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Game\GameType;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\Legacy\LegacyRow;

final readonly class DibiGameIndex implements GameIndex
{
    public function __construct(
        private Connection    $db,
        private GameFilterSql $sql,
    ) {
    }

    public function rows(
        GameFilter $filter,
        GameSort   $sort = GameSort::Start,
        bool       $descending = true,
        ?int       $limit = null,
        int        $offset = 0,
    ): array {
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [g.id], [g.system], [g.code], [g.start], [g.end], [g.game_type], [g.mode_name], [m.mode_id],
                    [g.group_id], [g.music_id], [g.synced_at]
             FROM [games] [g] LEFT JOIN [game_legacy_modes] [m] ON [m.game_id] = [g.id]
             WHERE %and ORDER BY %by %lmt %ofs',
            $this->sql->conditions($filter),
            $this->sql->order($sort, $descending),
            $limit,
            $offset === 0 ? null : $offset,
        );

        return array_map(static fn (LegacyRow $row): GameRow => new GameRow(
            id        : $row->int('id'),
            system    : System::from($row->string('system')),
            code      : $row->string('code'),
            start     : new DateTimeImmutable($row->string('start')),
            end       : $row->date('end'),
            type      : GameType::from($row->string('game_type')),
            modeName  : $row->stringOrNull('mode_name'),
            modeNumber: $row->intOrNull('mode_id'),
            groupId   : $row->intOrNull('group_id'),
            musicId   : $row->intOrNull('music_id'),
            syncedAt  : $row->date('synced_at'),
        ), $rows);
    }

    public function count(GameFilter $filter): int {
        $count = QueryRows::fetch($this->db, 'SELECT COUNT(*) AS [count] FROM [games] [g] WHERE %and', $this->sql->conditions($filter));

        return max(0, $count[0]->int('count'));
    }

    public function countsPerDay(GameFilter $filter): array {
        /** @var Row[] $rows */
        $rows = $this->db->select(['games', 'g'], 'DATE_FORMAT([g.start], %s) AS [day], COUNT(*) AS [count]', '%Y-%m-%d')
            ->where('%and', $this->sql->conditions($filter))
            ->groupBy('[day]')
            ->orderBy('[day]')
            ->cacheTags(...self::CACHE_TAGS)
            ->fetchAll();
        $counts = [];
        foreach ($rows as $row) {
            /** @var object{day:string,count:int} $row */
            $counts[$row->day] = $row->count;
        }

        return $counts;
    }
}
