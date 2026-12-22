<?php

declare(strict_types=1);

namespace App\Tools\GameLoading;

use App\Core\Info;
use App\Models\System;

/**
 * Where the load file (`0000.game`) of a system's console is written and read: the system's own load directory when it
 * exists, otherwise the directory of the system type under `LMX_DIR`. One rule for the game loaders and for the agent
 * gateway that sends the file's content.
 */
final class GameLoadDirectory
{
    public static function for(System $system): string {
        $loadDir = $system->gameLoadDir;
        if ( ! file_exists($loadDir) || ! is_dir($loadDir)) {
            $loadDir = LMX_DIR . Info::get($system->type->value . '_load_file', 'games/');
        }
        return $loadDir;
    }
}
