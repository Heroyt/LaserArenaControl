<?php

declare(strict_types=1);

namespace Tests\Support\Pages;

use App\Core\App;
use App\Game\Application\GameMigration;
use App\Game\Application\GameMigrationOptions;
use App\Game\Application\UnifiedGamesSwitch;
use Lsr\Caching\Cache;
use Lsr\Db\Connection;
use Lsr\Db\DB;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\NoLegacyModeMapping;
use Nette\Caching\Cache as NetteCache;
use Nette\Caching\Storage;
use RuntimeException;

/**
 * The database and the application of one page of the second run, in the page's own process: the games the test
 * prepared in the legacy tables are migrated as `games:migrate` does it, without recalculating, the legacy games are
 * deleted and the switch is turned on. All in a transaction that is rolled back, so the test keeps its legacy games.
 * A page that still reads the legacy tables finds nothing there: it can pass only if what it shows comes from elsewhere,
 * or asks about no game at all.
 */
final readonly class UnifiedPageRun
{
    private const string SWITCH = 'game.unifiedSwitch';

    private function __construct(private Connection $db) {
    }

    public static function begin(): self {
        $container = App::getContainer();
        $db = DB::getConnection();
        $migration = App::getServiceByType(GameMigration::class);
        if ($migration === null || $db !== App::getServiceByType(Connection::class)) {
            throw new RuntimeException('The migration does not use the application\'s connection');
        }
        if ($container->isCreated(self::SWITCH)) {
            throw new RuntimeException('The switch was read while the application started');
        }
        $container->removeService(self::SWITCH);
        $container->addService(self::SWITCH, new UnifiedGamesSwitch(true));

        $db->begin();
        $options = new GameMigrationOptions(new NoLegacyModeMapping(), write: true, recalculate: false);
        foreach ([System::Evo5, System::Evo6] as $system) {
            $migration->backfill($migration->source($system), $options);
            $db->query('DELETE FROM %n', $system->value . '_games');
        }
        self::clearCache();

        return new self($db);
    }

    public function end(): void {
        if ((int) $this->db->query('SELECT @@in_transaction')->fetchSingle() !== 1) {
            throw new RuntimeException('The page committed the transaction: the legacy games of the test are gone');
        }
        $this->db->rollback();
        // What the page cached from these tables must not reach the next test
        self::clearCache();
    }

    private static function clearCache(): void {
        $cache = App::getService('cache');
        assert($cache instanceof Cache);
        $cache->clean([NetteCache::All => true]);
        // The tests' `cache` stores nothing; the fragments the templates cache are in the storage itself
        $storage = App::getService('cache.storage');
        assert($storage instanceof Storage);
        $storage->clean([NetteCache::All => true]);
    }
}
