<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use App\Game\Application\Query\GameIndex;
use DateTimeInterface;
use Lsr\Caching\Cache;
use Lsr\Db\Connection;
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
     * @param list<Game> $games
     * @param DateTimeInterface|null $at Null takes the mark back: the games are to be sent again
     */
    public function markSynced(array $games, ?DateTimeInterface $at): void {
        if ($games === []) {
            return;
        }
        $this->db->update('games', ['synced_at' => $at], ['[id] IN %in', array_map(static fn (Game $game): int => (int) $game->id, $games)]);
        $this->forget($games);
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
