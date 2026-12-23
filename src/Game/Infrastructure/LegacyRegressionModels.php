<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use App\Core\Info;
use App\Exceptions\GameModeNotFoundException;
use App\Exceptions\InsufficientRegressionDataException;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\GameModes\AbstractMode;
use App\GameModels\Tools\Lasermaxx\RegressionStatCalculator;
use Lsr\Db\DB;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\GameType;
use Lsr\LgDomain\Migration\MappedGame;
use Lsr\LgDomain\Migration\MappedGameStage;
use Lsr\LgDomain\Skill\RegressionModels;
use Lsr\LgDomain\Skill\RegressionTarget;
use WeakMap;

/**
 * LAC's regression models for recalculating the skill of migrated games (D-128): the models fitted on the arena's own
 * games, one set per mode for modes that are not rankable. As a stage it notes the legacy mode of each game, so it has
 * to run before the recalculation.
 *
 * A stored model is used as it is; a missing one is computed for this run only. The migration never stores a model
 * ({@see RegressionStatCalculator::getHitsModel()} would), so it does not change how the arena counts live games.
 */
final class LegacyRegressionModels implements RegressionModels, MappedGameStage
{
    /** @var WeakMap<Game, AbstractMode|null> */
    private WeakMap $modes;

    /** @var array<string, AbstractMode|null> Legacy modes by system and id */
    private array $legacyModes = [];

    /** @var array<string, list<float>|null> */
    private array $models = [];

    public function __construct(private readonly RegressionStatCalculator $calculator) {
        /** @var WeakMap<Game, AbstractMode|null> $modes */
        $modes = new WeakMap();
        $this->modes = $modes;
    }

    public function process(MappedGame $mapped): void {
        $id = $mapped->legacy->game->intOrNull('id_mode');
        if ($id === null) {
            $this->modes[$mapped->game] = null;
            return;
        }
        $system = $mapped->game->system->value;
        $key = $system . ':' . $id;
        if ( ! array_key_exists($key, $this->legacyModes)) {
            try {
                $this->legacyModes[$key] = GameModeFactory::getById($id, ['system' => $system]);
            } catch (GameModeNotFoundException) {
                $this->legacyModes[$key] = null;
            }
        }
        $this->modes[$mapped->game] = $this->legacyModes[$key];
    }

    public function model(RegressionTarget $target, Game $game, GameType $type): ?array {
        $mode = $this->modes[$game] ?? null;
        $type = GameModeType::from($type->value);
        $key = $target->name . ':' . $type->value . ':' . ($mode !== null && ! $mode->rankable ? $mode->id : '');
        if (array_key_exists($key, $this->models)) {
            return $this->models[$key];
        }
        // The key the calculator stores the model under
        $suffix = $mode !== null && ! $mode->rankable ? (string) $mode->id : '';
        $stored = $this->stored(
            match ($target) {
                RegressionTarget::Hits      => 'hitModel' . $type->value . $suffix,
                RegressionTarget::Deaths    => 'deathModel' . $type->value . $suffix,
                RegressionTarget::HitsOwn   => 'hitsOwnModel' . $suffix,
                RegressionTarget::DeathsOwn => 'deathsOwnModel' . $suffix,
            },
        );
        try {
            /** @var numeric[] $model */
            $model = empty($stored) ? match ($target) {
                RegressionTarget::Hits      => $this->calculator->calculateHitRegression($type, $mode),
                RegressionTarget::Deaths    => $this->calculator->calculateDeathRegression($type, $mode),
                RegressionTarget::HitsOwn   => $this->calculator->calculateHitOwnRegression($mode),
                RegressionTarget::DeathsOwn => $this->calculator->calculateDeathOwnRegression($mode),
            } : $stored;
        } catch (InsufficientRegressionDataException) {
            return $this->models[$key] = null;
        }

        return $this->models[$key] = array_values(array_map(floatval(...), $model));
    }

    /**
     * A stored model, only read: {@see Info::get()} writes a value of the old serialization back in the new one.
     */
    private function stored(string $key): mixed {
        $value = DB::select(Info::TABLE, '[value]')->where('[key] = %s', $key)->fetchSingle(false);
        if ( ! is_string($value)) {
            return null;
        }
        $model = @igbinary_unserialize($value);

        return is_array($model) ? $model : @unserialize($value, ['allowed_classes' => false]);
    }
}
