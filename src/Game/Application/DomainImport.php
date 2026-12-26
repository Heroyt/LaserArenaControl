<?php

declare(strict_types=1);

namespace App\Game\Application;

use App\Game\Infrastructure\LacRegressionModels;
use App\GameModels\Game\GameModes\AbstractMode;
use App\GameModels\Game\Lasermaxx\Game as LaserMaxxGame;
use App\GameModels\Tools\Lasermaxx\RegressionStatCalculator;
use Closure;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\Stats\Evo5PlayerStats;
use Lsr\LgDomain\Game\Stats\Evo6PlayerStats;
use Lsr\LgDomain\Skill\GunNumbers;
use Lsr\LgDomain\Skill\SkillCalculator;

/**
 * The import path on the domain (LAC-31): the parsed game as a domain game, with what the import derives, the skill
 * and the relative hits and deaths, calculated by the domain. It stores nothing; {@see UnifiedImport} does, or the
 * legacy import saves the legacy game.
 */
final readonly class DomainImport
{
    public function __construct(
        private ParsedGameMapper         $mapper,
        private RegressionStatCalculator $regression,
        private GunNumbers               $guns,
    ) {
    }

    /**
     * @param LaserMaxxGame<*, *> $parsed A finished game with a code
     * @param (Closure(Game): void)|null $settle What the game still gets before its skill is calculated, such as the
     *                                           catalogue mode
     */
    public function build(LaserMaxxGame $parsed, ?Closure $settle = null): Game {
        $game = $this->mapper->map($parsed);
        $settle?->__invoke($game);
        $skill = new SkillCalculator(
            new LacRegressionModels($this->regression, $parsed->mode instanceof AbstractMode ? $parsed->mode : null),
            $this->guns,
        );
        $skill->apply($game);
        foreach ($game->players() as $player) {
            $stats = $player->stats;
            if ($stats instanceof Evo5PlayerStats || $stats instanceof Evo6PlayerStats) {
                // Four decimals, as the columns hold them.
                $hits = $skill->relativeHits($player);
                $deaths = $skill->relativeDeaths($player);
                $stats->relativeHits = $hits === null ? null : round($hits, 4);
                $stats->relativeDeaths = $deaths === null ? null : round($deaths, 4);
            }
        }

        return $game;
    }
}
