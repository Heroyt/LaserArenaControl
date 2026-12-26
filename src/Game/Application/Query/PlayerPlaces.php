<?php

declare(strict_types=1);

namespace App\Game\Application\Query;

/**
 * The values of the players of some games, for the place of one of them.
 */
final readonly class PlayerPlaces
{
    /** @param array<value-of<PlayerValue>,array<int,int>> $counts For each value: players by the amount they have */
    public function __construct(private array $counts) {
    }

    /**
     * @return string The place of a player with this much: one number, or the range the equal players share (`2-4`)
     */
    public function place(PlayerValue $value, int $amount): string {
        $better = 1;
        $same = 0;
        foreach ($this->counts[$value->value] ?? [] as $other => $players) {
            if ($other > $amount) {
                $better += $players;
            } elseif ($other === $amount) {
                $same = $players;
            }
        }

        return $same === 1 ? (string) $better : $better . '-' . ($better + $same - 1);
    }
}
