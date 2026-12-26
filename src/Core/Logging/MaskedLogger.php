<?php

declare(strict_types=1);

namespace App\Core\Logging;

use Lsr\Logging\Interface\StorageInterface;
use Lsr\Logging\Logger;
use Lsr\Logging\Storage\DailyLogStorage;

/**
 * The daily log file of {@see Logger}, written through {@see CredentialMask}.
 */
final class MaskedLogger extends Logger
{
    public function __construct(string $path, string $fileName = 'logging', ?StorageInterface $storage = null) {
        parent::__construct($path, $fileName, $storage ?? new DailyLogStorage($path, $fileName, new CredentialMask()));
    }
}
