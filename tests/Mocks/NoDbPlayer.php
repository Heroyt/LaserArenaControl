<?php

declare(strict_types=1);

namespace Tests\Mocks;

use App\Models\Auth\Player;

/**
 * User lookup that behaves as if the database was empty (for result parser tests).
 */
class NoDbPlayer extends Player
{
    public static function getByCode(string $code): ?static {
        return null;
    }
}
