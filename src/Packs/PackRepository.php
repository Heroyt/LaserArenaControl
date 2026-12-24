<?php

declare(strict_types=1);

namespace App\Packs;

use DateTimeImmutable;
use DateTimeInterface;
use Dibi\Row;
use Lsr\Db\DB;

/**
 * The pack tables (`config/migrations/packs.neon`). Stateless, safe in a long-running worker. Times are the server's.
 */
class PackRepository
{
    public const string BATTERIES = 'pack_batteries';
    public const string GAMES = 'pack_games';
    public const string DROPOUTS = 'pack_dropouts';
    public const string SERVICE = 'pack_service';
    /** Drop-outs older than this say nothing about the pack now. */
    private const string DROPOUT_WINDOW = '-60 days';

    /** Whether an agent has ever told anything about the packs of the system. */
    public function isReporting(int $systemId): bool {
        return DB::select(self::BATTERIES, '1')->where('id_system = %i', $systemId)->limit(1)->fetchSingle(false) !== null
            || DB::select(self::DROPOUTS, '1')->where('id_system = %i', $systemId)->limit(1)->fetchSingle(false) !== null;
    }

    /**
     * Keep the levels that changed since the last reading.
     *
     * @param array<int, int> $levels By vest number
     */
    public function saveLevels(int $systemId, array $levels, DateTimeInterface $readAt): void {
        $latest = $this->latestLevels($systemId);
        foreach ($levels as $vest => $level) {
            if (($latest[$vest]['level'] ?? null) !== $level) {
                DB::insert(self::BATTERIES, ['id_system' => $systemId, 'vest_num' => $vest, 'level' => $level, 'read_at' => $readAt]);
            }
        }
    }

    /**
     * @return array<int, array{level: int, at: DateTimeImmutable}> By vest number
     */
    private function latestLevels(int $systemId): array {
        $levels = [];
        $rows = DB::select(self::BATTERIES, '[vest_num], [level], [read_at]')
            ->where(
                '[id] IN (SELECT MAX([id]) FROM %n WHERE [id_system] = %i GROUP BY [vest_num])',
                self::BATTERIES,
                $systemId,
            )
            ->fetchAll(cache: false);
        foreach ($rows as $row) {
            $levels[(int) $row->vest_num] = ['level' => (int) $row->level, 'at' => $this->time($row->read_at)];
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
    }

    public function saveDropout(
        int               $systemId,
        string            $run,
        int               $seq,
        int               $gameSeq,
        ?string           $resultsFile,
        int               $vest,
        DateTimeInterface $at,
        bool              $afterEnd,
    ): void {
        // A resent batch repeats its events: the run and the number of the event tell them apart.
        DB::insertIgnore(
            self::DROPOUTS,
            [
                'id_system'    => $systemId,
                'run'          => $run,
                'seq'          => $seq,
                'game_seq'     => $gameSeq,
                'results_file' => $resultsFile,
                'vest_num'     => $vest,
                'at'           => $at,
                'after_end'    => $afterEnd ? 1 : 0,
            ],
        );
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
     * @return array<int, PackFacts> By vest number, of the packs anything is known about
     */
    public function facts(int $systemId, DateTimeImmutable $now): array {
        /** @var array<int, array<string, mixed>> $facts */
        $facts = [];
        foreach ($this->latestLevels($systemId) as $vest => $level) {
            $facts[$vest] = ['level' => $level['level'], 'readAt' => $level['at']];
        }
        $games = DB::select(
            self::GAMES,
            '[vest_num], MAX(IF([lost] = 0, [played_at], NULL)) AS [results_at], '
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
        }
        foreach ($this->dropoutGames($systemId, $now->modify(self::DROPOUT_WINDOW)) as $game) {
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
        /** @var array<int, PackFacts> */
        return array_map(static fn (array $f): PackFacts => new PackFacts(...$f), $facts);
    }

    /**
     * The drop-outs of each pack in each game, oldest first.
     *
     * @return list<array{vest: int, run: string, gameSeq: int, count: int, at: DateTimeImmutable}>
     */
    public function dropoutGames(int $systemId, DateTimeInterface $since): array {
        $rows = DB::select(self::DROPOUTS, '[vest_num], [run], [game_seq], COUNT(*) AS [count], MAX([at]) AS [at]')
            ->where('[id_system] = %i AND [at] >= %dt', $systemId, $since)
            ->groupBy('[vest_num], [run], [game_seq]')
            ->orderBy('MAX([at])')
            ->fetchAll(cache: false);
        $games = [];
        foreach ($rows as $row) {
            $games[] = [
                'vest'    => (int) $row->vest_num,
                'run'     => (string) $row->run,
                'gameSeq' => (int) $row->game_seq,
                'count'   => (int) $row->count,
                'at'      => $this->time($row->at),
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
