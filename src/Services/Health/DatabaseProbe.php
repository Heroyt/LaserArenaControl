<?php

declare(strict_types=1);

namespace App\Services\Health;

use Lsr\Db\Connection;
use Override;

/**
 * The database answers a trivial query.
 */
final readonly class DatabaseProbe implements HealthProbe
{
    public function __construct(private Connection $connection) {
    }

    #[Override]
    public function name(): string {
        return 'database';
    }

    #[Override]
    public function check(): void {
        $this->connection->query('SELECT 1');
    }
}
