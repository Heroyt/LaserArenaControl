<?php

declare(strict_types=1);

namespace Tests\Support\Golden;

use App\GameModels\Game\GameModes\AbstractMode;
use App\GameModels\Tools\Lasermaxx\RegressionStatCalculator;
use Lsr\Lg\Results\Enums\GameModeType;

/**
 * Regression models pinned to constants.
 *
 * The production models are fitted to the arena's own game history (database view + `info` table), so skill values
 * are different on every installation. The golden files pin the models, which keeps the *formulas* (how a model is
 * turned into an expected hit count, then into skill) under test and the numbers reproducible.
 *
 * Inputs of the models: team games `[teammates, enemies, game length]`, solo games `[enemies, game length]`.
 */
final class FixedRegressionStatCalculator extends RegressionStatCalculator
{
    public function __construct() {
        // The parent builds a calculator that is never used here.
    }

    public function getHitsModel(GameModeType $type, ?AbstractMode $mode = null): array {
        return $type === GameModeType::TEAM ? [4.0, 2.0, 2.5, 3.0] : [5.0, 2.0, 3.5];
    }

    public function getDeathsModel(GameModeType $type, ?AbstractMode $mode = null): array {
        return $type === GameModeType::TEAM ? [6.0, -0.5, 2.5, 3.0] : [3.0, 3.0, 3.5];
    }

    public function getHitsOwnModel(?AbstractMode $mode = null): array {
        return [0.5, 0.75, 0.0, 0.1];
    }

    public function getDeathsOwnModel(?AbstractMode $mode = null): array {
        return [0.5, 0.75, 0.0, 0.1];
    }
}
