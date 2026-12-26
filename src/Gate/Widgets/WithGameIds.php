<?php

declare(strict_types=1);

namespace App\Gate\Widgets;

use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameIndex;
use App\Game\Application\Query\GameRow;
use App\Game\Application\Query\GameSort;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\GameModes\AbstractMode;
use App\Gate\GateGames;
use DateTimeImmutable;
use DateTimeInterface;
use Lsr\Db\DB;

trait WithGameIds
{
    /**
     * @var array{rankable:array<string, int[]>|null,all:array<string, int[]>|null}
     */
    protected array $gameIds = [
        'rankable' => null,
        'all'      => null,
    ];

    /** The index of the unified tables; null with the switch to them off */
    abstract protected function unifiedIndex(): ?GameIndex;

    /** @var int[] */
    protected array $rankableModeIds {
        get {
            if ( ! isset($this->rankableModeIds)) {
                /** @var int[] $rows */
                $rows = DB::select(AbstractMode::TABLE, 'id_mode')
                    ->where('[rankable] = true')
                    ->cacheTags(AbstractMode::TABLE)
                    ->fetchPairs();
                $this->rankableModeIds = $rows;
            }
            return $this->rankableModeIds;
        }
    }

    public function getGameIds(
        ?DateTimeInterface $dateFrom = null,
        ?DateTimeInterface $dateTo = null,
        ?array             $systems = [],
        bool               $rankableOnly = false,
    ): array {
        if (
            (($rankableOnly && $this->gameIds['rankable'] === null)
                || ( ! $rankableOnly && $this->gameIds['all'] === null))
            && ($index = $this->unifiedIndex()) !== null
        ) {
            $this->loadUnifiedGames($index, $dateFrom ?? new DateTimeImmutable(), $dateTo ?? new DateTimeImmutable(), $systems);
        }
        if (
            ($rankableOnly && $this->gameIds['rankable'] === null)
            || ( ! $rankableOnly && $this->gameIds['all'] === null)
        ) {
            $gameIds = [];
            $dateFrom ??= new DateTimeImmutable();
            $dateTo ??= new DateTimeImmutable();
            $query = GameFactory::queryGames(true, fields: ['id_mode'])
                ->where('DATE([start]) BETWEEN %d AND %d', $dateFrom, $dateTo);
            if (isset($systems) && count($systems) > 0) {
                $query->where('[system] IN %in', $systems);
            }

            if ($rankableOnly) {
                $query->where('[id_mode] IN %in', $this->rankableModeIds);
            }

            /** @var array<string,array<int,object{id_game:int,system:string,id_mode:int,start:DateTimeInterface,end:DateTimeInterface}>> $games */
            $games = $query->fetchAssoc('system|id_game', cache: false);
            foreach ($games as $system => $systemGames) {
                $gameIds[$system] ??= array_keys($systemGames);
            }

            if ($rankableOnly) {
                $this->gameIds['rankable'] = $gameIds;
            } else {
                $this->gameIds['all'] = $gameIds;
            }
        }
        if ($rankableOnly) {
            assert($this->gameIds['rankable'] !== null);
            return $this->gameIds['rankable'];
        }
        assert($this->gameIds['all'] !== null);
        return $this->gameIds['all'];
    }

    /**
     * The finished games of the days, from the unified tables: keeps their ids by system, all of them and the rankable.
     *
     * @param string[]|null $systems
     *
     * @return list<GameRow> In the order of the legacy query: by system, within it as they were stored
     */
    private function loadUnifiedGames(
        GameIndex         $index,
        DateTimeInterface $dateFrom,
        DateTimeInterface $dateTo,
        ?array            $systems,
    ): array {
        $supported = array_values(GameFactory::getSupportedSystems());
        $rows = $index->rows(
            new GameFilter(
                systems : GateGames::systems(array_values($systems ?? [])),
                from    : $dateFrom,
                to      : $dateTo,
                finished: true,
            ),
            GameSort::Id,
            descending: false,
        );
        // Stable, so the games of a system stay in the order of their ids
        usort(
            $rows,
            static fn (GameRow $a, GameRow $b): int => array_search($a->system->value, $supported, true)
                <=> array_search($b->system->value, $supported, true),
        );
        $all = $rankable = [];
        foreach ($rows as $row) {
            $all[$row->system->value][] = $row->id;
            if (in_array($row->modeNumber, array_map(intval(...), $this->rankableModeIds), true)) {
                $rankable[$row->system->value][] = $row->id;
            }
        }
        $this->gameIds = ['all' => $all, 'rankable' => $rankable];

        return $rows;
    }

    public function setGameIds(?array $gameIds): static {
        // Reset all game IDs if null is provided
        if ($gameIds === null) {
            $this->gameIds = [
                'rankable' => null,
                'all'      => null,
            ];
            return $this;
        }

        // Check if the provided array is not already in the expected format
        if ( ! isset($gameIds['rankable']) && ! isset($gameIds['all'])) {
            /** @var array<string, int[]> $gameIds */
            $this->gameIds = [
                'rankable' => null,
                'all'      => $gameIds, // Treat as 'all' game IDs
            ];
            return $this;
        }

        /** @var array{rankable:array<string, int[]>|null, all:array<string, int[]>|null} $gameIds */
        $this->gameIds = $gameIds;
        return $this;
    }
}
