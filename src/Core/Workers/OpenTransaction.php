<?php

declare(strict_types=1);

namespace App\Core\Workers;

use Lsr\Db\Connection;
use Lsr\Db\DB;
use PDO;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * A request or a job ends with no database transaction open, so what is saved after a failed one is kept.
 */
final class OpenTransaction
{
    public static function exists(): bool {
        $connection = self::connection();
        return $connection !== null && self::isOpenOn($connection);
    }

    /**
     * @param string $after What has just ended, for the log
     */
    public static function rollback(LoggerInterface $logger, string $after): void {
        $connection = self::connection();
        if ($connection === null) {
            return;
        }
        try {
            if ( ! self::isOpenOn($connection)) {
                return;
            }
            $logger->error(sprintf('A database transaction was left open and was rolled back after %s.', $after));
            try {
                // One level at a time: a nested transaction is a savepoint of the outer one.
                do {
                    $connection->rollback();
                } while (self::isOpenOn($connection));
            } catch (Throwable $e) {
                $connection->connection->disconnect();
                throw $e;
            }
        } catch (Throwable $e) {
            // The end of a request or a job must not fail because of this.
            $logger->error(
                sprintf('A database transaction was left open and could not be rolled back after %s.', $after),
                ['exception' => $e],
            );
        }
    }

    private static function connection(): ?Connection {
        try {
            return DB::getConnection();
        } catch (RuntimeException) {
            // No database is set up in this process.
            return null;
        }
    }

    private static function isOpenOn(Connection $connection): bool {
        // A request that used no database must not open a connection here.
        if ( ! $connection->connection->isConnected()) {
            return false;
        }
        $resource = $connection->connection->getDriver()->getResource();
        return $resource instanceof PDO && $resource->inTransaction();
    }
}
