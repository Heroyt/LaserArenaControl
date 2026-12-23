<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use InvalidArgumentException;
use Lsr\LgDomain\Migration\LegacyMetaDecoder;

/**
 * The `meta` of a legacy game of LAC: an igbinary array, base64 encoded (`App\Models\WithMetaData`), or plain in older
 * rows.
 */
final class LacLegacyMetaDecoder implements LegacyMetaDecoder
{
    public function decode(string $raw): array {
        if ($raw === '') {
            return [];
        }
        foreach ([base64_decode($raw, true), $raw] as $binary) {
            if ($binary === false || $binary === '') {
                continue;
            }
            $value = @igbinary_unserialize($binary);
            if (is_array($value)) {
                /** @var array<string, mixed> $value */
                return $value;
            }
        }
        throw new InvalidArgumentException('The legacy meta is not an array in a known format.');
    }
}
