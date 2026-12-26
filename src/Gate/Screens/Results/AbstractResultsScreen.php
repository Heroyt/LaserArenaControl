<?php

declare(strict_types=1);

namespace App\Gate\Screens\Results;

use App\Game\Application\View\ModeView;
use App\GameModels\Game\GameModes\AbstractMode;
use App\Gate\Screens\GateScreen;
use App\Gate\Screens\ReloadTimerInterface;
use App\Gate\Screens\WithReloadTimer;
use App\Gate\Settings\GateSettings;
use App\Gate\Settings\ResultsSettings;

abstract class AbstractResultsScreen extends GateScreen implements ResultsScreenInterface, ReloadTimerInterface
{
    use WithResultsSettings;
    use WithReloadTimer;

    /** The legacy mode of the shown game, also of a view of the unified tables: the screens of a mode are chosen by it */
    protected function legacyMode(): ?AbstractMode {
        $mode = $this->game?->mode;
        return $mode instanceof ModeView ? $mode->mode : $mode;
    }

    public static function getGroup(): string {
        return lang('Výsledky', domain: 'gate', context: 'screens.groups');
    }

    /**
     * @inheritDoc
     */
    public static function getSettingsForm(): string {
        return 'gate/settings/results.latte';
    }

    /**
     * @inheritDoc
     */
    public static function buildSettingsFromForm(array $data): GateSettings {
        return new ResultsSettings(isset($data['time']) ? (int) $data['time'] : null);
    }

    public function isActive(): bool {
        bdump($this->getReloadTimer());
        return $this->getReloadTimer() > 0;
    }

    /**
     * Get the number of seconds before this screen should be reloaded (inactive).
     *
     * @return int Seconds before reload
     */
    public function getReloadTimer(): int {
        return $this->getSettings()->time - (time() - ($this->game?->end?->getTimestamp() ?? 0)) + 2;
    }
}
