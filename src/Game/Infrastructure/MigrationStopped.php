<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use RuntimeException;

/** The run was asked to stop (a signal): the batch in progress is rolled back. */
final class MigrationStopped extends RuntimeException
{
}
