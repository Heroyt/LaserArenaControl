<?php

declare(strict_types=1);

namespace App\Gate\Settings;

use App\Agent\Live\LiveHiddenEnd;
use App\Gate\Models\GateScreenModel;
use App\Gate\Screens\LiveGameScreen;
use App\Gate\Screens\TimerScreen;

/**
 * The hidden end set on the live game screens of the gates, also those a timer rotates. The live feed is one for all of
 * them and for the public API, so the longest time of any of them holds; without a configured live screen the default
 * does.
 */
readonly class GateLiveHiddenEnd implements LiveHiddenEnd
{
    public function minutes(): int {
        $screens = GateScreenModel::query()
            ->where('screen_serialized IN %in', [LiveGameScreen::getDiKey(), TimerScreen::getDiKey()])
            ->get();
        return self::longest($screens) ?? LiveGameSettings::DEFAULT_HIDDEN_MINUTES;
    }

    /**
     * @param iterable<GateScreenModel> $screens
     * @return int|null Null without a live screen among them
     */
    public static function longest(iterable $screens): ?int {
        $minutes = null;
        foreach ($screens as $model) {
            // Not `getScreen()`: that sets this model's trigger on the shared screen service, which the gate is using.
            $screen = $model->screenSerialized;
            $settings = $model->getSettings();
            $set = null;
            if ($screen === LiveGameScreen::getDiKey()) {
                $set = $settings instanceof LiveGameSettings ? $settings->hiddenMinutes : LiveGameSettings::DEFAULT_HIDDEN_MINUTES;
            } elseif ($screen === TimerScreen::getDiKey() && $settings instanceof TimerSettings) {
                $set = self::longest($settings->children);
            }
            if ($set !== null) {
                $minutes = max($minutes ?? 0, $set);
            }
        }
        return $minutes;
    }
}
