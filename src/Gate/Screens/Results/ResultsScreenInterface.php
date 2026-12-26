<?php

declare(strict_types=1);

namespace App\Gate\Screens\Results;

use App\Game\Application\View\GameView;
use App\GameModels\Game\Game;
use App\Gate\Screens\GateScreen;
use App\Gate\Screens\WithSettings;
use App\Gate\Settings\ResultsSettings;

/**
 * @extends WithSettings<ResultsSettings>
 */
interface ResultsScreenInterface extends WithSettings
{
    public function isActive(): bool;

    /**
     * @template G of Game
     * @param  G|null  $game
     * @return GateScreen
     */
    public function setGame(Game|GameView|null $game): GateScreen;
}
