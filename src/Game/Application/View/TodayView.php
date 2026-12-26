<?php

declare(strict_types=1);

namespace App\Game\Application\View;

use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameStatistics;
use App\Game\Application\Query\GameTotals;
use App\Game\Application\Query\PlayerPlaces;
use App\Game\Application\Query\PlayerValue;

/**
 * The games of one day of a game's system, as the print places its players among them. Asks only when something of it is
 * shown, with one query for the totals and one for every place together.
 */
final class TodayView
{
    public int $games {
        get => $this->totals()->games;
    }
    public int $teams {
        get => $this->totals()->teams;
    }
    public int $players {
        get => $this->totals()->players;
    }

    private ?GameTotals $totals = null;
    private ?PlayerPlaces $places = null;

    public function __construct(
        private readonly GameStatistics $statistics,
        private readonly GameFilter     $day,
    ) {
    }

    /**
     * @param string $property The value compared: `score`, `accuracy`, `hits` or `deaths`
     *
     * @return string One place, or the range the equal players share (`2-4`)
     */
    public function getPlayerOrder(PlayerView $player, string $property): string {
        $this->places ??= $this->statistics->places($this->day);
        return $this->places->place(PlayerValue::from($property), $player->$property);
    }

    private function totals(): GameTotals {
        return $this->totals ??= $this->statistics->totals($this->day);
    }
}
