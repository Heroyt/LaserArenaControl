<?php

declare(strict_types=1);

namespace App\Agent\Timeline;

use App\Agent\Live\LiveEvent;
use DateTimeImmutable;
use Dibi\Row;
use Lsr\Db\DB;

/**
 * The live events a replay needs, kept in the database from their arrival (`live_events`). A `ranking` (player names) and
 * what only moves the live screens (`remaining`, `scores`, `peers`) are not kept.
 */
readonly class LiveEventArchive
{
    public const string TABLE = 'live_events';
    public const array KEPT = ['phase', 'hit', 'power', 'pods', 'lives', 'podHit', 'noShots'];

    /**
     * Keep the events of one batch in one statement. An event sent again changes nothing.
     *
     * @param array<int, list<LiveEvent>> $games Events by the game of the feed (`gameSeq`)
     * @return list<int> The games of the feed that got events
     */
    public function keep(int $systemId, string $run, array $games, DateTimeImmutable $now): array {
        $rows = [];
        $kept = [];
        foreach ($games as $gameSeq => $events) {
            foreach ($events as $event) {
                if ( ! in_array($event->event, self::KEPT, true)) {
                    continue;
                }
                $kept[$gameSeq] = true;
                $rows[] = [
                    'system_id'   => $systemId,
                    'run'         => mb_substr($run, 0, 64),
                    'game_seq'    => $gameSeq,
                    'seq'         => $event->seq,
                    'event'       => $event->event,
                    'at'          => $event->at,
                    'received_at' => $now,
                    'game_file'   => $event->game === null ? null : self::fileName($event->game),
                    'game_start'  => $event->gameStart,
                    'data'        => json_encode($event->data, JSON_THROW_ON_ERROR, LiveEvent::JSON_DEPTH),
                ];
            }
        }
        if ($rows !== []) {
            DB::query('INSERT IGNORE INTO %n', self::TABLE, ...$rows);
        }

        return array_keys($kept);
    }

    /** The name a result file and the live feed share: the file without its folder and extension. */
    public static function fileName(string $path): string {
        return mb_substr(pathinfo(str_replace('\\', '/', $path), PATHINFO_FILENAME), 0, 100);
    }

    /**
     * What is known of games of the feed: the file the console gave the game, the imported game its events are stored
     * with, and the first observation.
     *
     * @param list<int> $gameSeqs
     * @return list<array{gameSeq: int, file: string|null, code: string|null, since: string}>
     */
    public function feedGames(int $systemId, string $run, array $gameSeqs): array {
        $rows = DB::query(
            'SELECT [game_seq], MAX([game_file]) AS [game_file], MAX([game_code]) AS [game_code], MIN(COALESCE([at], [received_at])) AS [since]
             FROM %n WHERE [system_id] = %i AND [run] = %s AND [game_seq] IN %in GROUP BY [game_seq]',
            self::TABLE,
            $systemId,
            mb_substr($run, 0, 64),
            $gameSeqs,
        )->fetchAll();

        return array_map(static fn (Row $row): array => [
            'gameSeq' => (int) $row->game_seq,
            'file'    => $row->game_file === null ? null : (string) $row->game_file,
            'code'    => $row->game_code === null ? null : (string) $row->game_code,
            'since'   => (string) $row->since,
        ], $rows);
    }

    /**
     * @return list<KeptEvent> Every event of one game of the feed
     */
    public function feedGame(int $systemId, string $run, int $gameSeq): array {
        return $this->events(
            DB::query(
                'SELECT DISTINCT [system_id], [run], [game_seq] FROM %n WHERE [system_id] = %i AND [run] = %s AND [game_seq] = %i',
                self::TABLE,
                $systemId,
                mb_substr($run, 0, 64),
                $gameSeq,
            )->fetchAll(),
        );
    }

    /**
     * Every event of the games of the feed that name the file, on the given systems, and of the ones already stored with
     * the game.
     *
     * @param list<int> $systemIds
     * @return list<KeptEvent>
     */
    public function candidates(array $systemIds, string $fileName, string $gameCode): array {
        return $this->events(
            DB::query(
                'SELECT DISTINCT [system_id], [run], [game_seq] FROM %n WHERE [game_code] = %s OR ([system_id] IN %in AND [game_file] = %s)',
                self::TABLE,
                $gameCode,
                $systemIds,
                $fileName,
            )->fetchAll(),
        );
    }

    /**
     * Note which game the events of the feed are stored with.
     *
     * @param list<KeptEvent> $events
     */
    public function bind(array $events, string $gameCode): void {
        $games = [];
        foreach ($events as $event) {
            if ($event->gameCode !== $gameCode) {
                $games[$event->feedGame()] = $event;
            }
        }
        foreach ($games as $event) {
            DB::query(
                'UPDATE %n SET [game_code] = %s WHERE [system_id] = %i AND [run] = %s AND [game_seq] = %i',
                self::TABLE,
                $gameCode,
                $event->systemId,
                $event->run,
                $event->gameSeq,
            );
        }
    }

    /**
     * Remove the games of the feed whose last event arrived before the time. The games of the feed stored with one game
     * go together, so what is left can always build that game's timeline again.
     *
     * @return array{games: int, events: int} What was removed and belonged to no imported game
     */
    public function prune(DateTimeImmutable $before): array {
        $rows = DB::query(
            'SELECT [system_id], [run], [game_seq], MAX([game_code]) AS [game_code], MAX([received_at]) AS [last], COUNT(*) AS [events]
             FROM %n GROUP BY [system_id], [run], [game_seq]',
            self::TABLE,
        )->fetchAll();
        /** @var array<string, list<Row>> $games */
        $games = [];
        foreach ($rows as $row) {
            $games[$row->game_code !== null ? 'code ' . $row->game_code : $row->system_id . '|' . $row->run . '|' . $row->game_seq][] = $row;
        }
        $unmatched = ['games' => 0, 'events' => 0];
        foreach ($games as $feedGames) {
            foreach ($feedGames as $row) {
                if ($row->last >= $before) {
                    continue 2;
                }
            }
            foreach ($feedGames as $row) {
                DB::query(
                    'DELETE FROM %n WHERE [system_id] = %i AND [run] = %s AND [game_seq] = %i',
                    self::TABLE,
                    $row->system_id,
                    $row->run,
                    $row->game_seq,
                );
                if ($row->game_code === null) {
                    ++$unmatched['games'];
                    $unmatched['events'] += (int) $row->events;
                }
            }
        }

        return $unmatched;
    }

    /**
     * @param array<int, Row> $games Rows naming games of the feed
     * @return list<KeptEvent> Their events, in the order the agent sent them
     */
    private function events(array $games): array {
        $events = [];
        foreach ($games as $game) {
            $rows = DB::query(
                'SELECT * FROM %n WHERE [system_id] = %i AND [run] = %s AND [game_seq] = %i ORDER BY [seq]',
                self::TABLE,
                $game->system_id,
                $game->run,
                $game->game_seq,
            )->fetchAll();
            foreach ($rows as $row) {
                $data = json_decode((string) $row->data, true, LiveEvent::JSON_DEPTH, JSON_THROW_ON_ERROR);
                $events[] = new KeptEvent(
                    (int) $row->system_id,
                    (string) $row->run,
                    (int) $row->game_seq,
                    (int) $row->seq,
                    (string) $row->event,
                    $row->at === null ? null : (string) $row->at,
                    DateTimeImmutable::createFromInterface($row->received_at),
                    $row->game_file === null ? null : (string) $row->game_file,
                    $row->game_start === null ? null : (string) $row->game_start,
                    is_array($data) ? $data : [],
                    $row->game_code === null ? null : (string) $row->game_code,
                );
            }
        }

        return $events;
    }
}
