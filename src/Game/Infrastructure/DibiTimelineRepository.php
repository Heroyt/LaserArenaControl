<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Dibi\Exception;
use Lsr\Db\Connection;
use Lsr\LgDomain\Repository\TimelineRepository;
use Lsr\LgDomain\Timeline\GameEvent;
use Lsr\LgDomain\Timeline\HitCompleteness;
use Lsr\LgDomain\Timeline\Timeline;
use Throwable;

/**
 * The timelines of the unified schema: `game_events` and the completeness in `game_timelines`.
 */
final readonly class DibiTimelineRepository implements TimelineRepository
{
    /** A long game has thousands of events: they are inserted in statements of this many rows. */
    private const int ROWS_PER_INSERT = 500;

    public function __construct(private Connection $db) {
    }

    /**
     * @throws Throwable
     */
    public function find(int $gameId): ?Timeline {
        $timeline = null;
        $this->db->transaction(function () use ($gameId, &$timeline): bool {
            $rows = QueryRows::fetch(
                $this->db,
                'SELECT [seq], [t_ms] AS [t], [type], [vest], [target_vest] AS [target], [value], [data]
                 FROM [game_events] WHERE [game_id] = %i ORDER BY [seq]',
                $gameId,
            );
            if ($rows === []) {
                return true;
            }
            $events = [];
            foreach ($rows as $row) {
                $values = $row->toArray();
                $data = $row->stringOrNull('data');
                $values['data'] = $data === null ? [] : json_decode($data, true, 512, JSON_THROW_ON_ERROR);
                $events[] = GameEvent::fromRow($values);
            }
            $timeline = new Timeline($events, $this->completeness($gameId));
            return true;
        });

        return $timeline;
    }

    /**
     * @throws Exception
     */
    public function completeness(int $gameId): ?HitCompleteness {
        $row = QueryRows::fetch(
            $this->db,
            'SELECT [hits_observed], [hits_matched], [hits_expected] FROM [game_timelines] WHERE [game_id] = %i',
            $gameId,
        )[0] ?? null;

        return $row === null
            ? null
            : new HitCompleteness($row->int('hits_observed'), $row->int('hits_matched'), $row->int('hits_expected'));
    }

    /**
     * @throws Throwable
     */
    public function save(int $gameId, Timeline $timeline): void {
        $rows = [];
        foreach ($timeline->events as $event) {
            $row = $event->toRow();
            $rows[] = [
                'game_id'     => $gameId,
                'seq'         => $row['seq'],
                't_ms'        => $row['t'],
                'type'        => $row['type'],
                'vest'        => $row['vest'],
                'target_vest' => $row['target'],
                'value'       => $row['value'],
                'data'        => $row['data'] === null ? null : json_encode($row['data'], JSON_THROW_ON_ERROR),
            ];
        }

        $this->db->transaction(function () use ($gameId, $timeline, $rows): bool {
            $this->delete($gameId);
            foreach (array_chunk($rows, self::ROWS_PER_INSERT) as $chunk) {
                $this->db->insert('game_events', ...$chunk);
            }
            $completeness = $timeline->completeness;
            if ($rows !== [] && $completeness !== null) {
                $this->db->insert('game_timelines', [
                    'game_id'       => $gameId,
                    'hits_observed' => $completeness->observed,
                    'hits_matched'  => $completeness->matched,
                    'hits_expected' => $completeness->expected,
                ]);
            }
            return true;
        });
    }

    /**
     * @throws Throwable
     */
    public function remove(int $gameId): void {
        $this->db->transaction(function () use ($gameId): bool {
            $this->delete($gameId);
            return true;
        });
    }

    /**
     * @throws Exception
     */
    private function delete(int $gameId): void {
        $this->db->delete('game_events', ['[game_id] = %i', $gameId]);
        $this->db->delete('game_timelines', ['[game_id] = %i', $gameId]);
    }
}
