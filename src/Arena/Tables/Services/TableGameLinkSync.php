<?php

declare(strict_types=1);

namespace App\Arena\Tables\Services;

use App\Core\App;
use App\Game\Application\UnifiedGamesSwitch;
use App\Install\InstallInterface;
use App\Install\InstallPrints;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Install step: brings `table_games` up to the legacy game tables. Goes away with them.
 *
 * With the unified game tables the links themselves are the truth and the step does nothing: games are no longer written
 * to the legacy tables, so their column would drop the link of every game played since.
 */
final class TableGameLinkSync implements InstallInterface
{
    use InstallPrints;

    public static function install(bool $fresh = false, ?OutputInterface $output = null): bool {
        $unified = App::getServiceByType(UnifiedGamesSwitch::class);
        assert($unified instanceof UnifiedGamesSwitch);
        if ($unified->enabled) {
            return true;
        }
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
