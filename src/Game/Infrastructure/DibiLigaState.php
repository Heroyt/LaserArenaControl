<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use App\Game\Application\Query\GameIndex;
use DateTimeInterface;
use Lsr\Caching\Cache;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Game\Game;
use Nette\Caching\Cache as NetteCache;

/**
 * What sending to LaserLiga writes into the unified tables: whether a game is there, and the accounts LaserLiga names for
 * its players. Only these columns are written, so a change made to the game meanwhile is kept.
 */
final readonly class DibiLigaState
{
    public function __construct(
        private Connection $db,
        private Cache      $cache,
    ) {
    }

    /**
     * Mark the games as sent: only those still as they were sent, so that a game imported again meanwhile stays to be
     * sent.
     *
     * @param list<Game> $games As they were sent
     * @param DateTimeInterface|null $at Null takes the mark back: the games are to be sent again
     *
     * @return list<Game> Those that have the mark now, or lost it
     */
    public function markSynced(array $games, ?DateTimeInterface $at): array {
        if ($games === []) {
            return [];
        }
        foreach ($games as $game) {
            $conditions = [['[id] = %i', $game->id]];
            if ($at !== null) {
                $conditions[] = ['[import_time] <=> %dt', $game->importTime];
                $conditions[] = ['[file_time] <=> %dt', $game->fileTime];
            }
            $this->db->update('games', ['synced_at' => $at], ['%and', $conditions]);
        }
        $this->forget($games);
        if ($at === null) {
            return $games;
        }
        $marked = QueryRows::fetch(
            $this->db,
            'SELECT [id] FROM [games] WHERE [id] IN %in AND [synced_at] IS NOT NULL',
            array_map(static fn (Game $game): int => (int) $game->id, $games),
        );
        $ids = array_map(static fn ($row): int => $row->int('id'), $marked);

        return array_values(array_filter($games, static fn (Game $game): bool => in_array((int) $game->id, $ids, true)));
    }

    public function setAccount(Game $game, int $playerId, int $userId): void {
        $this->db->update('game_players', ['user_id' => $userId], ['[id] = %i', $playerId]);
        $this->forget([$game]);
    }

    /**
     * What a saved game clears: the caches of its lists and pages, and its printed results.
     *
     * @param list<Game> $games
     */
    private function forget(array $games): void {
        $tags = GameIndex::CACHE_TAGS;
        foreach ($games as $game) {
            array_push($tags, 'games/' . $game->code, 'games/' . $game->start->format('Y-m-d'), 'games/' . $game->start->format('Y-m'));
            foreach (glob(TMP_DIR . 'results/' . $game->code . '*') ?: [] as $file) {
                @unlink($file);
            }
        }
        $this->cache->clean([NetteCache::Tags => array_values(array_unique($tags))]);
    }
}
