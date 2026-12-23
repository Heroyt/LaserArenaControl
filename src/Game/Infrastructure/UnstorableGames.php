<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Lsr\LgDomain\Migration\MappedGame;

/**
 * The games a run left out because the unified tables cannot hold them. lsr/lg-domain has no anomaly for this, so the
 * run keeps them itself.
 */
final class UnstorableGames
{
    /** @var list<string> */
    public private(set) array $messages = [];

    /** How many of them were stored before: the run counts them as updated */
    public private(set) int $updates = 0;

    public function __construct(private readonly UnifiedColumnLimits $limits) {
    }

    /**
     * @param list<MappedGame> $games
     *
     * @return list<MappedGame> The games that can be stored
     */
    public function filter(array $games): array {
        $storable = [];
        foreach ($games as $mapped) {
            $problem = $this->limits->problem($mapped->game);
            if ($problem === null) {
                $storable[] = $mapped;
                continue;
            }
            $this->messages[] = sprintf(
                'The legacy %s game %d cannot be stored: %s',
                $mapped->game->system->value,
                $mapped->legacyId,
                $problem,
            );
            if ($mapped->game->id !== null) {
                ++$this->updates;
            }
        }

        return $storable;
    }
}
