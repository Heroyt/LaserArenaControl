<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use App\Game\Application\Query\GameIndex;
use Closure;
use Lsr\Caching\Cache;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\Migration\DibiGameWriter;
use Lsr\LgDomain\Migration\GameWriter;
use Lsr\LgDomain\Migration\LegacyAnomaly;
use Lsr\LgDomain\Migration\MappedGame;
use Nette\Caching\Cache as NetteCache;
use RuntimeException;
use Throwable;

/**
 * The library's writer of a batch of migrated games, with what LAC keeps beside them: the legacy mode numbers are stored
 * in the transaction of the batch, and the cached counts of games are cleaned once it is committed. A run that stops
 * leaves every game it has not reached as it was.
 */
final readonly class MigratedGameWriter implements GameWriter
{
    /** As long as the library's writer waits for another run's batch */
    private const int COMMIT_WAIT = 120;

    /** @param Closure(): void $beforeCommit The run's heartbeat: it may end the run, which rolls the batch back */
    public function __construct(
        private Connection    $db,
        private GameWriter    $writer,
        private DibiModeNumbers $numbers,
        private Cache         $cache,
        private Closure       $beforeCommit,
    ) {
    }

    /**
     * @param list<MappedGame> $games
     *
     * @return list<LegacyAnomaly>
     * @throws Throwable
     */
    public function write(array $games): array {
        // The writer's lock of a commit, taken around it too: it is held until this transaction is committed
        $locked = $this->db->query('SELECT GET_LOCK(CONCAT(%s, MD5(DATABASE())), %i)', DibiGameWriter::COMMIT_LOCK, self::COMMIT_WAIT)->fetchSingle();
        if ( ! is_numeric($locked) || (int) $locked !== 1) {
            throw new RuntimeException('Another migration is still storing its batch.');
        }
        try {
            $rejected = [];
            $this->db->transaction(function () use ($games, &$rejected): bool {
                $rejected = $this->writer->write($games);
                $this->numbers->store($this->numbersOf($games, $rejected));
                ($this->beforeCommit)();

                return true;
            });
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(CONCAT(%s, MD5(DATABASE())))', DibiGameWriter::COMMIT_LOCK)->fetchSingle();
        }
        $this->cache->clean([NetteCache::Tags => GameIndex::CACHE_TAGS]);

        return $rejected;
    }

    /**
     * @param list<MappedGame>    $games
     * @param list<LegacyAnomaly> $rejected
     *
     * @return array<int,int|null> The legacy mode number of each game the batch stored, by its unified id
     */
    private function numbersOf(array $games, array $rejected): array {
        $left = [];
        foreach ($rejected as $anomaly) {
            $left[$anomaly->legacyId] = true;
        }
        $numbers = [];
        foreach ($games as $mapped) {
            // A new game the writer could not store has no id
            if ($mapped->game->id !== null && ! isset($left[$mapped->legacyId])) {
                $numbers[$mapped->game->id] = $mapped->legacy->game->intOrNull('id_mode');
            }
        }

        return $numbers;
    }
}
