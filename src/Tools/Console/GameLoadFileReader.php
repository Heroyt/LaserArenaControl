<?php

declare(strict_types=1);

namespace App\Tools\Console;

use App\Models\System;
use App\Tools\GameLoading\GameLoadDirectory;

/**
 * Reads the load file (`0000.game`) that the game loader wrote for the console of a system, from the same directory
 * the loader writes it to.
 */
class GameLoadFileReader
{
    /** A command is one line of at most 1 MiB; the base64 of a larger file would not fit. */
    public const int MAX_BYTES = 524288;

    public function read(System $system): ?string {
        $file = trailingSlashIt(GameLoadDirectory::for($system)) . '0000.game';
        if ( ! is_file($file) || ! is_readable($file)) {
            return null;
        }
        // The size first: a file that cannot go into one command line is not read at all.
        $size = filesize($file);
        if ($size === false || $size > self::MAX_BYTES) {
            return null;
        }
        $content = file_get_contents($file);
        return $content === false ? null : $content;
    }
}
