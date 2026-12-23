<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use App\Exceptions\InsufficientRegressionDataException;
use App\GameModels\Game\GameModes\AbstractMode;
use App\GameModels\Tools\Lasermaxx\RegressionStatCalculator;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\GameType;
use Lsr\LgDomain\Skill\RegressionModels;
use Lsr\LgDomain\Skill\RegressionTarget;

/**
 * LAC's regression models for the domain's skill calculation: the models fitted on the arena's own games, one set per
 * mode for modes that are not rankable.
 */
final readonly class LacRegressionModels implements RegressionModels
{
    /**
     * @param AbstractMode|null $mode The mode of the game the models are asked for
     */
    public function __construct(
        private RegressionStatCalculator $calculator,
        private ?AbstractMode            $mode,
    ) {
    }

    public function model(RegressionTarget $target, Game $game, GameType $type): ?array {
        $type = GameModeType::from($type->value);
        try {
            $model = match ($target) {
                RegressionTarget::Hits      => $this->calculator->getHitsModel($type, $this->mode),
                RegressionTarget::Deaths    => $this->calculator->getDeathsModel($type, $this->mode),
                RegressionTarget::HitsOwn   => $this->calculator->getHitsOwnModel($this->mode),
                RegressionTarget::DeathsOwn => $this->calculator->getDeathsOwnModel($this->mode),
            };
        } catch (InsufficientRegressionDataException) {
            return null;
        }

        return array_values(array_map(floatval(...), $model));
    }
}
