<?php

declare(strict_types=1);

namespace Tests\Support;

use Lsr\Core\App;
use Lsr\Db\Connection;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use RuntimeException;

/**
 * Runs a test on empty unified game tables and leaves the database as it was: everything happens in a transaction
 * that is rolled back. The repositories' own transactions become savepoints of it.
 */
trait UnifiedGamesSandbox
{
    private Connection $db;

    #[Before]
    protected function openSandbox(): void {
        $db = App::getServiceByType(Connection::class);
        if ( ! $db instanceof Connection) {
            throw new RuntimeException('No database connection.');
        }
        $this->db = $db;
        $this->db->begin();
        // Teams, players, hits, statistics, settings and timelines cascade.
        $this->db->delete('games');
    }

    #[After]
    protected function closeSandbox(): void {
        $this->db->rollback();
    }

    /**
     * @return int Rows of the table
     */
    private function rowCount(string $table): int {
        return (int) $this->db->query('SELECT COUNT(*) FROM %n', $table)->fetchSingle();
    }
}
