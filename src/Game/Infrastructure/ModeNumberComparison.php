<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Lsr\LgDomain\Migration\MappedGame;
use Lsr\LgDomain\Migration\MappedGameStage;

/**
 * For the verification of the migration: the legacy mode number of each mapped game against the stored one.
 */
final class ModeNumberComparison implements MappedGameStage
{
    /** @var list<string> Migrated games whose stored mode number is not the legacy one: `evo5 12` */
    public array $differing = [];

    /** @param array<int,int> $stored By legacy id, of the system being verified */
    public function __construct(private readonly array $stored) {
    }

    public function process(MappedGame $mapped): void {
        // A game that is not migrated is reported as missing
        if ($mapped->game->id === null) {
            return;
        }
        if ($mapped->legacy->game->intOrNull('id_mode') !== ($this->stored[$mapped->legacyId] ?? null)) {
            $this->differing[] = $mapped->game->system->value . ' ' . $mapped->legacyId;
        }
    }
}
