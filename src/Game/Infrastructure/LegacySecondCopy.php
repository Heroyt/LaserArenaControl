<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

/** A legacy game stored a second time, which the migration leaves out. */
final readonly class LegacySecondCopy
{
    public function __construct(
        public int    $id,
        public string $code,
        /** The copy that is migrated instead */
        public int    $keptId,
        public string $keptCode,
        /** Whether this copy was sent to LaserLiga too */
        public bool   $sent,
    ) {
    }
}
