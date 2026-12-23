<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use RuntimeException;

/** The run that held the {@see MigrationLock} does not hold it any more: it must not store anything else. */
final class MigrationLockLost extends RuntimeException
{
}
