<?php

declare(strict_types=1);

namespace App\CQRS\CommandHandlers;

use App\Core\Telemetry\Telemetry;
use App\CQRS\CommandResponses\ClearGroupsCommandResponse;
use App\CQRS\Commands\ClearGroupsCommand;
use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameIndex;
use App\Game\Application\UnifiedGamesSwitch;
use App\GameModels\Game\Game;
use App\Models\GameGroup;
use DateTimeImmutable;
use Lsr\CQRS\CommandHandlerInterface;
use Lsr\CQRS\CommandInterface;
use Lsr\Db\DB;

class ClearGroupsCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private readonly UnifiedGamesSwitch $unifiedGames,
        private readonly GameIndex          $games,
    ) {
    }

    /**
     * @param  ClearGroupsCommand  $command
     */
    public function handle(CommandInterface $command): ClearGroupsCommandResponse {
        $logger = Telemetry::logger(LOG_DIR, 'clear_groups');
        $logger->info('Clearing groups...');
        $response = new ClearGroupsCommandResponse();

        $groups = DB::select(GameGroup::TABLE, '*')
            ->where('[active] = 1')
            ->fetchIterator(false);
        $hourAgo = new DateTimeImmutable('-1 hour');
        $twoDaysAgo = new DateTimeImmutable('-2 days');
        // With the unified tables: when the finished games of every active group started, read at once
        $starts = $this->unifiedGames->enabled ? $this->startsOfActiveGroups() : null;
        foreach ($groups as $row) {
            $group = GameGroup::get($row->id_group, $row);
            // Filter out groups that were created in the last hour
            if ($group->createdAt !== null && $group->createdAt > $hourAgo) {
                continue;
            }
            // Check if group has games
            assert($group->id !== null);
            $groupStarts = $starts === null
                ? array_map(static fn (Game $game) => $game->start, $group->games)
                : $starts[$group->id] ?? [];
            if ($groupStarts === []) {
                // Delete groups without games
                if ( ! $group->delete()) {
                    $logger->error('Failed to delete group: ' . $group->id);
                    continue;
                }
                $response->deleted++;
            }
            // Check if group's last game is older than 2 days.
            $lastDate = new DateTimeImmutable('1970-01-01');
            foreach ($groupStarts as $start) {
                if ($start > $lastDate) {
                    $lastDate = $start;
                }
            }
            if ($lastDate < $twoDaysAgo) {
                // Hide groups with games older than 2 days
                $group->active = false;
                if ( ! $group->save()) {
                    $logger->error('Failed to hide group: ' . $group->id);
                    continue;
                }
                $response->hidden++;
            }
        }
        GameGroup::clearModelCache();
        $logger->info('Cleared groups: ' . $response->deleted . ' deleted, ' . $response->hidden . ' hidden');

        return $response;
    }

    /** @return array<int, list<DateTimeImmutable>> By group id; a group without a finished game has no entry */
    private function startsOfActiveGroups(): array {
        $ids = array_map(
            intval(...),
            array_values(DB::select(GameGroup::TABLE, '[id_group]')->where('[active] = 1')->fetchPairs(cache: false)),
        );
        $starts = [];
        foreach ($this->games->rows(new GameFilter(finished: true, groupIds: $ids)) as $game) {
            $starts[(int) $game->groupId][] = $game->start;
        }
        return $starts;
    }
}
