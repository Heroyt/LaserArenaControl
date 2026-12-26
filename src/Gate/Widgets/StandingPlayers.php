<?php

declare(strict_types=1);

namespace App\Gate\Widgets;

use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameReader;
use App\Game\Application\Query\PlayerStanding;
use App\Game\Application\Query\StoredGame;
use App\Game\Application\View\GameViews;
use App\Game\Application\View\PlayerView;
use Lsr\Caching\Cache;

/**
 * The players a statistics query found, as templates read them: in their games, which are loaded in one go and cached
 * until a writer cleans the tag of one of them, so a screen that polls does not load them again.
 */
final readonly class StandingPlayers
{
    public function __construct(
        private GameReader $reader,
        private GameViews  $views,
        private Cache      $cache,
    ) {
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
        foreach ($this->games($codes) as $stored) {
            $game = $this->views->fromStored($stored);
            foreach ($game->domain->players() as $player) {
                $players[$game->id][$player->vest] = $game->player($player);
            }
        }

        return array_map(static fn (PlayerStanding $standing): PlayerView => $players[$standing->gameId][$standing->vest], $standings);
    }

    /**
     * @param list<string> $codes
     *
     * @return list<StoredGame>
     */
    private function games(array $codes): array {
        sort($codes);

        return $this->cache->load(
            'gate.players.' . md5(implode(',', $codes)),
            fn (): array => $this->reader->find(new GameFilter(codes: $codes)),
            [
                'tags'   => ['gate', ...array_map(static fn (string $code): string => 'games/' . $code, $codes)],
                'expire' => '1 days',
            ],
        );
    }
}
