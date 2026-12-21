<?php

declare(strict_types=1);

namespace Tests\Mocks;

use App\Models\GameGroup;
use Dibi\Row;
use Lsr\Orm\Exceptions\ModelNotFoundException;

/**
 * Game group lookup that behaves as if the database was empty (for result parser tests).
 */
class NoDbGameGroup extends GameGroup
{
    public static function get(int $id, ?Row $row = null): static {
        throw new ModelNotFoundException('Game group ' . $id . ' not found');
    }
}
