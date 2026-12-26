<?php

declare(strict_types=1);

namespace App\Game\Application;

use Closure;
use Lsr\LgDomain\Db\Migration\UniqueKeys;
use Lsr\LgDomain\Migration\DeathOwnTable;
use Lsr\LgDomain\Migration\LegacyModeMapping;

/**
 * How a run of the migration maps and writes games.
 */
final readonly class GameMigrationOptions
{
    /**
     * @param bool $write Store the games; false reads and maps them and stores nothing
     * @param int $batch Games read, mapped and written at once
     * @param Closure(): void|null $heartbeat Called before each game is mapped and before it is written; it may end
     *                                        the run, which rolls the batch in progress back
     * @param bool $recalculate Recalculate the skill; false keeps the legacy values, for comparing what reads the
     *                          migrated games with what read the legacy ones
     */
    public function __construct(
        public LegacyModeMapping $mapping,
        public ?DeathOwnTable    $deathOwn = null,
        public bool              $write = false,
        public int               $batch = 500,
        public ?Closure          $heartbeat = null,
        public UniqueKeys       $uniqueKeys = new UniqueKeys(),
        public bool             $recalculate = true,
    ) {
    }
}
