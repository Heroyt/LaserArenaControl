<?php

declare(strict_types=1);

namespace App\Game\Application;

use App\Exceptions\InsufficientRegressionDataException;
use App\Game\Application\Query\RegressionData;
use App\Game\Application\Query\RegressionValue;
use App\GameModels\Game\GameModes\AbstractMode;
use App\GameModels\Tools\Lasermaxx\RegressionStatCalculator;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\LgDomain\Game\GameType;

/**
 * LAC's regression models, fitted on the games of the tables the switch chooses: the legacy ones as the shared
 * calculator reads them, or the samples of {@see RegressionData}, fitted by the same code. Stored models, their keys
 * and the predictions from them are the shared calculator's in both.
 */
final class SwitchedRegressionStatCalculator extends RegressionStatCalculator
{
    /** The shared calculator fits no model on fewer samples */
    private const int MINIMUM_SAMPLES = 10;

    public function __construct(
        private readonly UnifiedGamesSwitch $unifiedGames,
        private readonly RegressionData     $data,
    ) {
        parent::__construct();
    }

    public function calculateHitRegression(GameModeType $type, ?AbstractMode $mode = null): array {
        if ( ! $this->unifiedGames->enabled) {
            return parent::calculateHitRegression($type, $mode);
        }
        return $this->fit($type === GameModeType::TEAM ? RegressionValue::HitsOther : RegressionValue::Hits, $type, $mode);
    }

    public function calculateDeathRegression(GameModeType $type, ?AbstractMode $mode = null): array {
        if ( ! $this->unifiedGames->enabled) {
            return parent::calculateDeathRegression($type, $mode);
        }
        return $this->fit($type === GameModeType::TEAM ? RegressionValue::DeathsOther : RegressionValue::Deaths, $type, $mode);
    }

    public function calculateHitOwnRegression(?AbstractMode $mode = null): array {
        if ( ! $this->unifiedGames->enabled) {
            return parent::calculateHitOwnRegression($mode);
        }
        return $this->fit(RegressionValue::HitsOwn, GameModeType::TEAM, $mode);
    }

    public function calculateDeathOwnRegression(?AbstractMode $mode = null): array {
        if ( ! $this->unifiedGames->enabled) {
            return parent::calculateDeathOwnRegression($mode);
        }
        return $this->fit(RegressionValue::DeathsOwn, GameModeType::TEAM, $mode);
    }

    /**
     * @return numeric[]
     * @throws InsufficientRegressionDataException
     */
    private function fit(RegressionValue $value, GameModeType $type, ?AbstractMode $mode): array {
        // A mode that is not rankable has models of its own, the rankable ones share theirs
        $samples = $this->data->samples(
            $value,
            GameType::from($type->value),
            $mode !== null && ! $mode->rankable ? $mode->id : null,
        );
        if (count($samples) < self::MINIMUM_SAMPLES) {
            throw new InsufficientRegressionDataException();
        }

        $linear = [];
        $multiplication = [];
        $squared = [];
        $matY = [];
        $actual = [];
        foreach ($samples as $sample) {
            // None of the counts can be negative; the shared calculator asks for that in its types
            $row = (object) [
                'value'       => $sample->value,
                'teammates'   => max(0, $sample->teammates),
                'enemies'     => max(0, $sample->enemies),
                'game_length' => max(0, $sample->gameLength),
            ];
            if ($type === GameModeType::TEAM) {
                $this->prepareDataTeam($row, $linear, $multiplication, $squared, $matY, $actual);
            } else {
                $this->prepareDataSolo($row, $linear, $multiplication, $squared, $matY, $actual);
            }
        }

        return $this->createAndCompareModels($matY, $actual, $linear, $multiplication, $squared);
    }
}
