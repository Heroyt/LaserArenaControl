<?php

declare(strict_types=1);

namespace App\Core\Workers;

use App\Core\Info;
use App\DataObjects\Theme;
use App\Services\LaserLiga\LigaApi;

/**
 * A request or a job uses the settings as they are saved when it starts.
 */
final class SavedSettings
{
    public static function reload(): void {
        Info::clearStaticCache();
        Theme::clearStaticCache();
        if (isset(LigaApi::$instance)) {
            LigaApi::$instance->reloadSettings();
        }
    }
}
