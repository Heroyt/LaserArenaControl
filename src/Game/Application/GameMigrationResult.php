<?php

declare(strict_types=1);

namespace App\Game\Application;

use Lsr\LgDomain\Migration\MigrationReport;

/** What a run did with the games of one system. */
final readonly class GameMigrationResult
{
    /**
     * @param list<string> $unstorable Games the unified tables cannot hold, each with the reason
     */
    public function __construct(
        public MigrationReport $report,
        public array           $unstorable,
    ) {
    }
}
