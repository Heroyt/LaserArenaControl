<?php

declare(strict_types=1);

namespace App\Tools\Console;

use App\Core\Info;
use App\Models\System;

/**
 * Reads the load file (`0000.game`) that the game loader wrote for the console of a system, from the same directory
 * the loader writes it to.
 */
class GameLoadFileReader
{
    public function read(System $system): ?string {
        $loadDir = $system->gameLoadDir;
        if ($loadDir === '' || ! is_dir($loadDir)) {
            $loadDir = LMX_DIR . Info::get($system->type->value . '_load_file', 'games/');
        }
        $file = trailingSlashIt($loadDir) . '0000.game';
        if ( ! is_dir($loadDir) || ! is_file($file) || ! is_readable($file)) {
            return null;
        }
        $content = file_get_contents($file);
        return $content === false ? null : $content;
    }
}
