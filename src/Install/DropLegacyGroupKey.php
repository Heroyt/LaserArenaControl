<?php

declare(strict_types=1);

namespace App\Install;

use App\Models\GameGroup;
use Dibi\Exception;
use Lsr\Db\DB;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Drops the key `games.group_id` → `game_groups` from databases that `next` installed with it: new session groups take
 * their ids from 1 000 000 in `session_groups`, and saving such a game would fail. Not a `modifications` entry, the
 * installers keep one version per table and the key's name is whatever the server gave it. The key to `session_groups`
 * comes at the cutover (LaserGameDomain docs/schema.md).
 */
final class DropLegacyGroupKey implements InstallInterface
{
    use InstallPrints;

    public static function install(bool $fresh = false, ?OutputInterface $output = null): bool {
        try {
            $names = DB::query(
                'SELECT [CONSTRAINT_NAME] AS [name] FROM [information_schema.KEY_COLUMN_USAGE]
                 WHERE [TABLE_SCHEMA] = DATABASE() AND [TABLE_NAME] = %s AND [COLUMN_NAME] = %s AND [REFERENCED_TABLE_NAME] = %s',
                'games',
                'group_id',
                GameGroup::TABLE,
            )->fetchAll();
            foreach ($names as $row) {
                self::printInfo('Dropping the foreign key of games.group_id', $output);
                DB::query('ALTER TABLE [games] DROP FOREIGN KEY %n', $row->name);
            }
        } catch (Exception $e) {
            self::printException($e, $output);
            return false;
        }

        return true;
    }
}
