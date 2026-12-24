<?php

declare(strict_types=1);

namespace App\Packs;

enum PackSeverity: string
{
    case OK = 'ok';
    /** The staff marked it as broken. */
    case OUT = 'out';
    /** Look at it before the next game. */
    case CHECK = 'check';
    /** Do not hand it out as it is. */
    case BAD = 'bad';

    public function label(): string {
        return match ($this) {
            self::OK    => lang('V pořádku', context: 'packs'),
            self::OUT   => lang('Mimo provoz', context: 'packs'),
            self::CHECK => lang('Zkontrolovat', context: 'packs'),
            self::BAD   => lang('Řešit hned', context: 'packs'),
        };
    }

    public function worse(self $other): self {
        $rank = static fn (self $s): int => match ($s) {
            self::OK    => 0,
            self::OUT   => 1,
            self::CHECK => 2,
            self::BAD   => 3,
        };
        return $rank($other) > $rank($this) ? $other : $this;
    }
}
