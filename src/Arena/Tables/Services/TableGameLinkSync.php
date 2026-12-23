<?php

declare(strict_types=1);

namespace App\Arena\Tables\Services;

use App\Install\InstallInterface;
use App\Install\InstallPrints;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Install step: brings `table_games` up to the legacy game tables. Goes away with them.
 */
final class TableGameLinkSync implements InstallInterface
{
    use InstallPrints;

    public static function install(bool $fresh = false, ?OutputInterface $output = null): bool {
        self::printInfo('Linking games to tables', $output);
        try {
            (new TableGameLinks())->reconcile();
        } catch (Throwable $e) {
            self::printError('Linking games to tables failed: ' . $e->getMessage(), $output);
            return false;
        }
        return true;
    }
}
