<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * An exception thrown when a page needs a laser game system, but none is active (e.g. an empty database)
 */
class NoActiveSystemsException extends RuntimeException
{
}
