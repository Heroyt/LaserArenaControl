<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Lsr\Db\Connection;
use Lsr\LgDomain\Exception\DuplicateGameCode;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Migration\AnomalyKind;
use Lsr\LgDomain\Migration\GameWriter;
use Lsr\LgDomain\Migration\LegacyAnomaly;
use Lsr\LgDomain\Migration\MappedGame;
use Throwable;

/**
 * Writes a batch of migrated games through the game repository, with their snapshots and id map entries, in one
 * transaction: an interrupted run leaves whole batches and continues after them. A game whose code belongs to another
 * game is left out and reported.
 */
final readonly class DibiGameWriter implements GameWriter
{
    public function __construct(
        private Connection          $db,
        private DibiGameRepository  $games,
        private DibiGameSnapshots   $snapshots,
        private DibiLegacyIdMap     $ids,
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
        try {
            $this->db->transaction(function () use ($games, &$rejected): bool {
                foreach ($games as $mapped) {
                    $game = $mapped->game;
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
                }
                $this->ids->flush();

                return true;
            });
        } finally {
            $this->ids->reset();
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
