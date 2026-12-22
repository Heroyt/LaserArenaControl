<?php

declare(strict_types=1);

namespace App\Devices;

use SensitiveParameter;

/**
 * A device together with its new plain token. This is the only moment the token exists in clear: show it once.
 */
final readonly class IssuedToken
{
    public function __construct(
        public Device $device,
        #[SensitiveParameter]
        public string $token,
    ) {
    }
}
