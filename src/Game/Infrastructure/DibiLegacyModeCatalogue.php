<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Lsr\Db\Connection;
use Lsr\LgDomain\Migration\LegacyModeCatalogue;

/**
 * Whether games of a legacy mode count for the rankings today (`game_modes.rankable`, D-134). Read once.
 */
final class DibiLegacyModeCatalogue implements LegacyModeCatalogue
{
    /** @var array<int, bool>|null */
    private ?array $rankable = null;

    public function __construct(private readonly Connection $db) {
    }

    public function isRankable(int $legacyModeId): ?bool {
        if ($this->rankable === null) {
            $this->rankable = [];
            foreach (QueryRows::fetch($this->db, 'SELECT [id_mode], [rankable] FROM [game_modes]') as $row) {
                $this->rankable[$row->int('id_mode')] = $row->bool('rankable');
            }
        }

        return $this->rankable[$legacyModeId] ?? null;
    }
}
