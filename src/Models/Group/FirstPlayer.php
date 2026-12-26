<?php

declare(strict_types=1);

namespace App\Models\Group;

/**
 * The player of the first game of a group under one name, from the unified tables. With the legacy tables it is that
 * game's player model; a group reads these fields of it, and replaces the skill and vest with those of all its games.
 */
final class FirstPlayer
{
    public function __construct(
        /** The row of the player in that game */
        public readonly ?int $id,
        public string        $name,
        public int           $skill,
        public int           $vest,
    ) {
    }
}
