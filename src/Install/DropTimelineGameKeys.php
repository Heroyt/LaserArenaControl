<?php

declare(strict_types=1);

namespace App\Install;

use Dibi\Exception;
use Lsr\Db\DB;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Drops the keys `game_events.game_id` and `game_timelines.game_id` → `games.id` before the tables are installed: from
 * lsr/lg-domain 0.1.0-alpha.5 the timelines hang on the game code and the column goes (LaserGameDomain docs/schema.md).
 * The names are whatever the server gave them, so they are read by column and target.
 */
final class DropTimelineGameKeys implements InstallInterface
{
    use InstallPrints;

    public static function install(bool $fresh = false, ?OutputInterface $output = null): bool {
        try {
            $keys = DB::query(
                'SELECT [TABLE_NAME] AS [table], [CONSTRAINT_NAME] AS [name] FROM [information_schema.KEY_COLUMN_USAGE]
                 WHERE [TABLE_SCHEMA] = DATABASE() AND [TABLE_NAME] IN %in AND [COLUMN_NAME] = %s AND [REFERENCED_TABLE_NAME] = %s',
                ['game_events', 'game_timelines'],
                'game_id',
                'games',
            )->fetchAll();
            foreach ($keys as $key) {
                self::printInfo('Dropping the foreign key of ' . $key->table . '.game_id', $output);
                DB::query('ALTER TABLE %n DROP FOREIGN KEY %n', $key->table, $key->name);
            }
        } catch (Exception $e) {
            self::printException($e, $output);
            return false;
        }

        return true;
    }
}
