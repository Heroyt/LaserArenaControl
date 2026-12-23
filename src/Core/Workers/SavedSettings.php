<?php

declare(strict_types=1);

namespace App\Core\Workers;

use App\Core\Info;
use App\DataObjects\Theme;
use App\Services\LaserLiga\LigaApi;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * A request or a job uses the settings as they are saved when it starts.
 */
final class SavedSettings
{
    public static function reload(LoggerInterface $logger): void {
        Info::clearStaticCache();
        Theme::clearStaticCache();
        if ( ! isset(LigaApi::$instance)) {
            return;
        }
        try {
            LigaApi::$instance->reloadSettings();
        } catch (Throwable $e) {
            // The work goes on with the address and key read last.
            $logger->warning('Cannot read the saved LaserLiga settings.', ['exception' => $e]);
        }
    }
}
