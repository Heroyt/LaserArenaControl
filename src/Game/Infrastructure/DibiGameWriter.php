<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Closure;
use Lsr\Db\Connection;
use Lsr\LgDomain\Exception\DuplicateGameCode;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Migration\AnomalyKind;
use Lsr\LgDomain\Migration\GameWriter;
use Lsr\LgDomain\Migration\LegacyAnomaly;
use Lsr\LgDomain\Migration\MappedGame;
use RuntimeException;
use Throwable;

/**
 * Writes a batch of migrated games through the game repository, with their snapshots and id map entries, in one
 * transaction: an interrupted run leaves whole batches and continues after them. A game whose code belongs to another
 * game is left out and reported, as is one the tables cannot hold; any other failure ends the run and names the game.
 */
final readonly class DibiGameWriter implements GameWriter
{
    public const string COMMIT_LOCK = 'lac-games-migrate';

    public function __construct(
        private Connection          $db,
        private DibiGameRepository  $games,
        private DibiGameSnapshots   $snapshots,
        private DibiLegacyIdMap     $ids,
        private UnstorableGames     $unstorable,
        /** Called before each game is written and before the commit; it may end the run, which rolls the batch back */
        private Closure             $beforeGame,
    ) {
    }

    /**
     * @param list<MappedGame> $games
     *
     * @return list<LegacyAnomaly>
     * @throws Throwable
     */
    public function write(array $games): array {
        $rejected = [];
        $games = $this->unstorable->filter($games);
        // Held until the batch is committed: a run that takes the lock over waits for it, so that a batch committed just
        // after the last check of the lock cannot overwrite what the new run writes
        if ((int) $this->db->query('SELECT GET_LOCK(%s, %i)', self::COMMIT_LOCK, MigrationLock::TTL)->fetchSingle() !== 1) {
            throw new RuntimeException('Another migration is still storing its batch.');
        }
        try {
            $this->db->transaction(function () use ($games, &$rejected): bool {
                foreach ($games as $mapped) {
                    ($this->beforeGame)();
                    $game = $mapped->game;
                    try {
                        if ($game->id !== null) {
                            $this->keepRosterLinks($game);
                        }
                        try {
                            $this->games->save($game);
                        } catch (DuplicateGameCode) {
                            $rejected[] = new LegacyAnomaly(
                                $game->system,
                                $mapped->legacyId,
                                AnomalyKind::DuplicateCode,
                                'the code ' . $game->code . ' belongs to another game',
                            );
                            continue;
                        }
                        assert($game->id !== null);
                        if ($mapped->snapshot !== null) {
                            $this->snapshots->save($game->id, $mapped->snapshot);
                        }
                        $mapped->recordIds($this->ids);
                    } catch (Throwable $e) {
                        throw new RuntimeException(
                            sprintf('The legacy %s game %d could not be stored: %s', $game->system->value, $mapped->legacyId, $e->getMessage()),
                            previous: $e,
                        );
                    }
                }
                $this->ids->flush();
                // Once more before the commit: a run whose lock was taken over must not store its last batch
                ($this->beforeGame)();

                return true;
            });
        } finally {
            $this->ids->reset();
            $this->db->query('SELECT RELEASE_LOCK(%s)', self::COMMIT_LOCK)->fetchSingle();
        }

        return $rejected;
    }

    /** The legacy rows know nothing of the roster links made since the game was migrated: writing it again keeps them. */
    private function keepRosterLinks(Game $game): void {
        assert($game->id !== null);
        $links = [];
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [id], [roster_member_id] FROM [game_players] WHERE [game_id] = %i AND [roster_member_id] IS NOT NULL',
            $game->id,
        );
        foreach ($rows as $row) {
            $links[$row->int('id')] = $row->int('roster_member_id');
        }
        foreach ($game->players() as $player) {
            if ($player->id !== null && isset($links[$player->id])) {
                $player->rosterMemberId = $links[$player->id];
            }
        }
    }
}
