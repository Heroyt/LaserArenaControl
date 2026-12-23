<?php

declare(strict_types=1);

namespace App\Gate\Settings;

use App\Agent\Live\LiveHiddenEnd;
use App\Gate\Models\GateScreenModel;
use App\Gate\Screens\LiveGameScreen;

/**
 * The hidden end set on the live game screens of the gates. The live feed is one for all of them and for the public API,
 * so the longest time of any of them holds; without a configured live screen the default does.
 */
readonly class GateLiveHiddenEnd implements LiveHiddenEnd
{
    public function minutes(): int {
        $minutes = null;
        $screens = GateScreenModel::query()->where('screen_serialized = %s', LiveGameScreen::getDiKey())->get();
        foreach ($screens as $screen) {
            $settings = $screen->getSettings();
            $set = $settings instanceof LiveGameSettings ? $settings->hiddenMinutes : LiveGameSettings::DEFAULT_HIDDEN_MINUTES;
            $minutes = max($minutes ?? 0, $set);
        }
        return $minutes ?? LiveGameSettings::DEFAULT_HIDDEN_MINUTES;
    }
}
