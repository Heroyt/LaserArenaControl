<?php

declare(strict_types=1);

namespace App\Game\Application\View;

use App\GameModels\Game\Lasermaxx\Evo5\GameModes\Zakladny as Evo5Zakladny;
use Lsr\LgDomain\Game\Stats\Evo5PlayerStats;

/**
 * The bases mode (Základny): the team that destroyed more wins.
 */
final class ZakladnyModeView extends CustomResultsModeView
{
    public function getWin(GameView $game): ?TeamView {
        $first = $game->teams->first();
        $second = $game->teams->last();
        if ($first === null || $second === null) {
            return null;
        }
        // The bonuses of a team's players are the bases its opponents destroyed
        return match ($this->getBasesDestroyed($first) <=> $this->getBasesDestroyed($second)) {
            1       => $second,
            -1      => $first,
            default => null,
        };
    }

    public function getBasesDestroyed(TeamView $team): int {
        $max = 0;
        foreach ($team->players as $player) {
            $stats = $player->domain->stats;
            // EVO-5 counts only the shields as destroyed bases
            $destroyed = $this->mode instanceof Evo5Zakladny && $stats instanceof Evo5PlayerStats
                ? $stats->bonus->shield
                : $player->getBonusCount();
            $max = max($max, $destroyed);
        }
        return $max;
    }

    public function getBaseNameForTeam(TeamView $team): string {
        // The only variants are MZ and ZM: the team of the top base is green (1) or blue (2)
        $topTeam = str_ends_with($team->game->modeName, 'ZM') ? 1 : 2;

        return $team->color === $topTeam
            ? lang('Horní základna', context: 'mode.zakladny', domain: 'results')
            : lang('Dolní základna', context: 'mode.zakladny', domain: 'results');
    }
}
