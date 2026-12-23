<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Lsr\LgDomain\Db\DibiGameSnapshots;
use Lsr\LgDomain\Migration\GameSnapshotRecord;
use Lsr\LgDomain\Migration\MappedGame;
use Lsr\LgDomain\Migration\MappedGameStage;

/** The snapshot half of `--verify`: the library's verifier compares the games only. */
final class SnapshotComparison implements MappedGameStage
{
    /** @var list<string> Migrated games whose stored snapshot is not the one the mapping gives: `evo5 12` */
    public private(set) array $differing = [];

    public function __construct(private readonly DibiGameSnapshots $snapshots) {
    }

    public function process(MappedGame $mapped): void {
        if ($mapped->snapshot === null || $mapped->game->id === null) {
            return;
        }
        $stored = $this->snapshots->find($mapped->game->id);
        if ($stored === null || self::values($stored) != self::values($mapped->snapshot)) {
            $this->differing[] = $mapped->game->system->value . ' ' . $mapped->legacyId;
        }
    }

    /** @return array<array-key, mixed> */
    private static function values(GameSnapshotRecord $record): array {
        return [$record->snapshot->toArray(), $record->manual, $record->rankable, $record->differences];
    }
}
