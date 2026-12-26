<?php

declare(strict_types=1);

namespace App\Gate\Widgets;

use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\PlayerStanding;
use App\Game\Application\View\GameViews;
use App\Game\Application\View\PlayerView;

/**
 * The players a statistics query found, as templates read them: in their games, which are loaded in one go.
 */
final readonly class StandingPlayers
{
    public function __construct(private GameViews $views) {
    }

    /**
     * @template K of array-key
     *
     * @param array<K,PlayerStanding> $standings
     *
     * @return array<K,PlayerView> In the order given
     */
    public function of(array $standings): array {
        if ($standings === []) {
            return [];
        }
        $codes = array_values(array_unique(array_map(static fn (PlayerStanding $standing): string => $standing->code, $standings)));
        $players = [];
        foreach ($this->views->find(new GameFilter(codes: $codes)) as $game) {
            foreach ($game->domain->players() as $player) {
                $players[$game->id][$player->vest] = $game->player($player);
            }
        }

        return array_map(static fn (PlayerStanding $standing): PlayerView => $players[$standing->gameId][$standing->vest], $standings);
    }
}
