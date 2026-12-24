<?php

declare(strict_types=1);

namespace App\Tools\ResultParsing;

use App\Models\GameGroup;
use Lsr\Lg\Results\Interface\Models\GameInterface;

/**
 * A result file may name a group that is gone, deleted since the game was loaded: it then asks for a new group, like a
 * file without one. The database is asked first, because `GameGroup::get()` of a missing id does not fail twice: the ORM
 * keeps the empty model of the first, failed load and returns it as the group to the next import of the same process.
 */
trait WithStoredGroups
{
    /** @phpstan-ignore missingType.generics */
    protected function setGroupFromMeta(GameInterface $game, array $meta): void {
        if (isset($meta['group']) && is_numeric($meta['group']) && ! GameGroup::exists((int) $meta['group'], false)) {
            $meta['group'] = 'new';
        }

        parent::setGroupFromMeta($game, $meta);
    }
}
