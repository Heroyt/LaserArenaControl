<?php

declare(strict_types=1);

namespace Tests\Mocks;

use App\Models\MusicMode;
use Dibi\Row;
use Lsr\Orm\Exceptions\ModelNotFoundException;

/**
 * Music mode lookup that behaves as if the database was empty (for result parser tests).
 */
class NoDbMusicMode extends MusicMode
{
    public static function get(int $id, ?Row $row = null): static {
        throw new ModelNotFoundException('Music mode ' . $id . ' not found');
    }
}
