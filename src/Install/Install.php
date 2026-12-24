<?php

declare(strict_types=1);

/**
 * @author Tomáš Vojík <xvojik00@stud.fit.vutbr.cz>, <vojik@wboy.cz>
 */

namespace App\Install;

use App\Arena\Tables\Services\TableGameLinkSync;
use App\Competition\Install\TournamentGateSeeder;
use Symfony\Component\Console\Output\OutputInterface;

class Install implements InstallInterface
{
    use InstallPrints;


    public static function install(bool $fresh = false, ?OutputInterface $output = null): bool {
        self::printInfo('Starting installation', $output);
        if (
            // Before the tables: their upgrade needs the old keys gone
            DropTimelineGameKeys::install($fresh, $output)
            && DbInstall::install($fresh, $output)
            && DropLegacyGroupKey::install($fresh, $output)
            && Seeder::install($fresh, $output)
            && TournamentGateSeeder::install($fresh, $output)
            && TableGameLinkSync::install($fresh, $output)
        ) {
            self::printInfo('Installation successful', $output);
            return true;
        }

        self::printError('Installation failed', $output);
        return false;
    }
}
