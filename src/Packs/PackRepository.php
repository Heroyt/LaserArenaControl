<?php

declare(strict_types=1);

namespace App\Packs;

use DateTimeImmutable;
use DateTimeInterface;
use Dibi\Row;
use Lsr\Db\DB;
use Lsr\LgDomain\Timeline\EventType;
use Lsr\LgDomain\Timeline\PackStatus as ConsoleStatus;

/**
 * The pack tables (`config/migrations/packs.neon`). Stateless, safe in a long-running worker. Times are the server's.
 */
class PackRepository
{
    public const string BATTERIES = 'pack_batteries';
    public const string GAMES = 'pack_games';
    public const string SERVICE = 'pack_service';
    public const string CONSOLE = 'pack_console';
    /** Drop-outs older than this say nothing about the pack now. */
    public const string DROPOUT_WINDOW = '-60 days';

    /** Whether an agent has ever told anything about the packs of the system: their levels, or a drop-out. */
    public function isReporting(int $systemId): bool {
        return DB::select(self::BATTERIES, '1')->where('id_system = %i', $systemId)->limit(1)->fetchSingle(false) !== null
            || DB::query(
                'SELECT 1 FROM %n [g] JOIN [game_events] [e] ON [e].[game_code] = [g].[game_code] AND [e].[vest] = [g].[vest_num]
                 WHERE [g].[id_system] = %i AND [e].[type] = %s AND [e].[code] = %i LIMIT 1',
                self::GAMES,
                $systemId,
                EventType::Status->value,
                ConsoleStatus::NoShotsYet->value,
            )->fetchSingle() !== null;
    }

    /**
     * Keep the levels that changed since the last reading, and when each was last read.
     *
     * @param array<int, int> $levels By vest number
     */
    public function saveLevels(int $systemId, array $levels, DateTimeInterface $readAt): void {
        $latest = $this->latestLevels($systemId);
        foreach ($levels as $vest => $level) {
            if (($latest[$vest]['level'] ?? null) !== $level) {
                DB::insert(
                    self::BATTERIES,
                    ['id_system' => $systemId, 'vest_num' => $vest, 'level' => $level, 'read_at' => $readAt, 'checked_at' => $readAt],
                );
            } else {
                DB::update(self::BATTERIES, ['checked_at' => $readAt], ['[id] = %i', $latest[$vest]['id']]);
            }
        }
    }

    /**
     * @return array<int, array{id: int, level: int, at: DateTimeImmutable}> By vest number; `at` of the last reading
     */
    private function latestLevels(int $systemId): array {
        $levels = [];
        $rows = DB::select(self::BATTERIES, '[id], [vest_num], [level], [checked_at]')
            ->where(
                '[id] IN (SELECT MAX([id]) FROM %n WHERE [id_system] = %i GROUP BY [vest_num])',
                self::BATTERIES,
                $systemId,
            )
            ->fetchAll(cache: false);
        foreach ($rows as $row) {
            $levels[(int) $row->vest_num] = ['id' => (int) $row->id, 'level' => (int) $row->level, 'at' => $this->time($row->checked_at)];
        }
        return $levels;
    }

    /**
     * The levels of each pack since a time, oldest first.
     *
     * @return array<int, list<int>> By vest number
     */
    public function levelHistory(int $systemId, DateTimeInterface $since, int $limit = 12): array {
        $history = [];
        $rows = DB::select(self::BATTERIES, '[vest_num], [level]')
            ->where('[id_system] = %i AND [read_at] >= %dt', $systemId, $since)
            ->orderBy('[read_at], [id]')
            ->fetchAll(cache: false);
        foreach ($rows as $row) {
            $history[(int) $row->vest_num][] = (int) $row->level;
        }
        return array_map(static fn (array $levels): array => array_slice($levels, -$limit), $history);
    }

    /**
     * What a game did to each of its packs, replacing what an earlier version of its file said.
     *
     * @param array<int, bool> $lost Whether the pack sent no results, by vest number
     */
    public function saveGame(
        int               $systemId,
        string            $gameCode,
        string            $resultsFile,
        DateTimeInterface $startedAt,
        DateTimeInterface $playedAt,
        array             $lost,
    ): void {
        // All of the game's rows or the ones it had: a vest missing from them would read as one with results.
        DB::getConnection()->transaction(static function () use ($systemId, $gameCode, $resultsFile, $startedAt, $playedAt, $lost): bool {
            DB::delete(self::GAMES, ['[id_system] = %i AND [game_code] = %s', $systemId, $gameCode]);
            foreach ($lost as $vest => $isLost) {
                DB::insert(
                    self::GAMES,
                    [
                        'id_system'    => $systemId,
                        'game_code'    => $gameCode,
                        'vest_num'     => $vest,
                        'results_file' => $resultsFile,
                        'started_at'   => $startedAt,
                        'played_at'    => $playedAt,
                        'lost'         => $isLost ? 1 : 0,
                    ],
                );
            }
            return true;
        });
    }

    /**
     * What System Use says of each pack. A message without a value (the database has no last contact) keeps the old one.
     *
     * @param array<int, array{lastContact: DateTimeInterface|null, batteryDate: string|null, cableDate: string|null, assemblyDate: string|null}> $packs By vest number
     */
    public function saveConsole(int $systemId, array $packs): void {
        foreach ($packs as $vest => $pack) {
            DB::query(
                'INSERT INTO %n %v ON DUPLICATE KEY UPDATE [last_contact] = COALESCE(VALUES([last_contact]), [last_contact]),
                 [battery_date] = COALESCE(VALUES([battery_date]), [battery_date]), [cable_date] = COALESCE(VALUES([cable_date]), [cable_date]),
                 [assembly_date] = COALESCE(VALUES([assembly_date]), [assembly_date])',
                self::CONSOLE,
                [
                    'id_system'     => $systemId,
                    'vest_num'      => $vest,
                    'last_contact'  => $pack['lastContact'],
                    'battery_date'  => $pack['batteryDate'],
                    'cable_date'    => $pack['cableDate'],
                    'assembly_date' => $pack['assemblyDate'],
                ],
            );
        }
    }

    /**
     * @return array<int, array{lastContact: DateTimeImmutable|null, batteryDate: DateTimeImmutable|null, cableDate: DateTimeImmutable|null, assemblyDate: DateTimeImmutable|null}>
     */
    public function console(int $systemId): array {
        $packs = [];
        $rows = DB::select(self::CONSOLE, '[vest_num], [last_contact], [battery_date], [cable_date], [assembly_date]')
            ->where('[id_system] = %i', $systemId)
            ->fetchAll(cache: false);
        foreach ($rows as $row) {
            $packs[(int) $row->vest_num] = [
                'lastContact'  => $this->optionalTime($row->last_contact),
                'batteryDate'  => $this->optionalTime($row->battery_date),
                'cableDate'    => $this->optionalTime($row->cable_date),
                'assemblyDate' => $this->optionalTime($row->assembly_date),
            ];
        }
        return $packs;
    }

    /**
     * @param 'repaired'|'charged' $kind
     */
    public function saveService(
        int               $systemId,
        int               $vest,
        string            $kind,
        DateTimeInterface $at,
        string            $parts = '',
        string            $note = '',
    ): void {
        DB::insert(
            self::SERVICE,
            ['id_system' => $systemId, 'vest_num' => $vest, 'kind' => $kind, 'at' => $at, 'parts' => $parts, 'note' => $note],
        );
    }

    /**
     * The newest repair of each pack.
     *
     * @return array<int, array{at: DateTimeImmutable, parts: string, note: string}> By vest number
     */
    public function lastRepairs(int $systemId): array {
        $repairs = [];
        $rows = DB::select(self::SERVICE, '[vest_num], [at], [parts], [note]')
            ->where('[id_system] = %i AND [kind] = %s', $systemId, 'repaired')
            ->orderBy('[at], [id]')
            ->fetchAll(cache: false);
        foreach ($rows as $row) {
            $repairs[(int) $row->vest_num] = [
                'at'    => $this->time($row->at),
                'parts' => (string) $row->parts,
                'note'  => (string) $row->note,
            ];
        }
        return $repairs;
    }

    /**
     * @param list<array{vest: int, count: int, at: DateTimeImmutable}>|null $dropoutGames {@see self::dropoutGames()} of at
     *                                                                                  least the window, when read already
     * @return array<int, PackFacts> By vest number, of the packs anything is known about
     */
    public function facts(
        int                $systemId,
        DateTimeImmutable  $now,
        ?DateTimeImmutable $contactReadAt = null,
        ?array             $dropoutGames = null,
    ): array {
        /** @var array<int, array<string, mixed>> $facts */
        $facts = [];
        foreach ($this->latestLevels($systemId) as $vest => $level) {
            $facts[$vest] = ['level' => $level['level'], 'readAt' => $level['at']];
        }
        $games = DB::select(
            self::GAMES,
            '[vest_num], MAX([played_at]) AS [played_at], MAX(IF([lost] = 0, [played_at], NULL)) AS [results_at], '
            . 'MAX(IF([lost] = 1, [played_at], NULL)) AS [lost_at], MAX([started_at]) AS [started_at]',
        )
            ->where('[id_system] = %i', $systemId)
            ->groupBy('[vest_num]')
            ->fetchAll(cache: false);
        foreach ($games as $row) {
            $vest = (int) $row->vest_num;
            $facts[$vest]['resultsAt'] = $this->optionalTime($row->results_at);
            $facts[$vest]['lostAt'] = $this->optionalTime($row->lost_at);
            $facts[$vest]['startedAt'] = $this->optionalTime($row->started_at);
            $facts[$vest]['playedAt'] = $this->optionalTime($row->played_at);
        }
        foreach ($dropoutGames ?? $this->dropoutGames($systemId, $now->modify(self::DROPOUT_WINDOW)) as $game) {
            // Oldest first: the last game stays.
            $facts[$game['vest']]['dropouts'] = $game['count'];
            $facts[$game['vest']]['dropoutAt'] = $game['at'];
        }
        $service = DB::select(self::SERVICE, '[vest_num], [kind], MAX([at]) AS [at]')
            ->where('[id_system] = %i', $systemId)
            ->groupBy('[vest_num], [kind]')
            ->fetchAll(cache: false);
        foreach ($service as $row) {
            $facts[(int) $row->vest_num][$row->kind === 'charged' ? 'chargedAt' : 'repairedAt'] = $this->time($row->at);
        }
        foreach ($this->lostSince($systemId, $now->modify('-30 days')) as $vest => $times) {
            $repaired = $facts[$vest]['repairedAt'] ?? null;
            $facts[$vest]['lostCount'] = count(array_filter($times, static fn (DateTimeImmutable $at): bool => $repaired === null || $at > $repaired));
        }
        foreach ($this->console($systemId) as $vest => $pack) {
            $facts[$vest]['lastContact'] = $pack['lastContact'];
            $facts[$vest]['contactReadAt'] = $contactReadAt;
        }
        /** @var array<int, PackFacts> */
        return array_map(static fn (array $f): PackFacts => new PackFacts(...$f), $facts);
    }

    /**
     * The drop-outs of each pack in each game, oldest first: the status rows "no shots yet" of the game's stored
     * timeline (`App\Agent\Timeline`), which holds them for a pack that had already hit somebody.
     *
     * @return list<array{vest: int, count: int, at: DateTimeImmutable}>
     */
    public function dropoutGames(int $systemId, DateTimeInterface $since): array {
        $rows = DB::query(
            'SELECT [g].[vest_num], [g].[started_at], COUNT(*) AS [count], MAX([e].[t_ms]) AS [t]
             FROM %n [g] JOIN [game_events] [e] ON [e].[game_code] = [g].[game_code] AND [e].[vest] = [g].[vest_num]
             WHERE [g].[id_system] = %i AND [g].[played_at] >= %dt AND [e].[type] = %s AND [e].[code] = %i
             GROUP BY [g].[vest_num], [g].[game_code], [g].[started_at]
             ORDER BY [g].[started_at]',
            self::GAMES,
            $systemId,
            $since,
            EventType::Status->value,
            ConsoleStatus::NoShotsYet->value,
        )->fetchAll();
        $games = [];
        foreach ($rows as $row) {
            $games[] = [
                'vest'  => (int) $row->vest_num,
                'count' => (int) $row->count,
                'at'    => $this->time($row->started_at)->modify(sprintf('+%d seconds', intdiv(max(0, (int) $row->t), 1000))),
            ];
        }
        return $games;
    }

    /**
     * The games a pack sent no results from since a time, by vest.
     *
     * @return array<int, list<DateTimeImmutable>>
     */
    public function lostSince(int $systemId, DateTimeInterface $since): array {
        $lost = [];
        $rows = DB::select(self::GAMES, '[vest_num], [played_at]')
            ->where('[id_system] = %i AND [lost] = 1 AND [played_at] >= %dt', $systemId, $since)
            ->fetchAll(cache: false);
        foreach ($rows as $row) {
            $lost[(int) $row->vest_num][] = $this->time($row->played_at);
        }
        return $lost;
    }

    /**
     * The last imported game: its packs that sent no results.
     *
     * @return array{code: string, playedAt: DateTimeImmutable, lost: list<int>}|null
     */
    public function lastGame(int $systemId): ?array {
        /** @var Row|null $last */
        $last = DB::select(self::GAMES, '[game_code], [played_at]')
            ->where('[id_system] = %i', $systemId)
            ->orderBy('[played_at] DESC')
            ->limit(1)
            ->fetch(false);
        if ($last === null) {
            return null;
        }
        $lost = DB::select(self::GAMES, '[vest_num]')
            ->where('[id_system] = %i AND [game_code] = %s AND [lost] = 1', $systemId, $last->game_code)
            ->orderBy('[vest_num]')
            ->fetchAll(cache: false);
        return [
            'code'     => (string) $last->game_code,
            'playedAt' => $this->time($last->played_at),
            'lost'     => array_values(array_map(static fn (Row $row): int => (int) $row->vest_num, $lost)),
        ];
    }

    private function time(mixed $value): DateTimeImmutable {
        return $value instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($value)
            : new DateTimeImmutable((string) $value);
    }

    private function optionalTime(mixed $value): ?DateTimeImmutable {
        return $value === null ? null : $this->time($value);
    }
}
