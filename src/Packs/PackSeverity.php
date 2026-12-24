<?php

declare(strict_types=1);

namespace App\Packs;

enum PackSeverity: string
{
    case OK = 'ok';
    /** Look at it before the next game. */
    case CHECK = 'check';
    /** Do not hand it out as it is. */
    case BAD = 'bad';

    public function label(): string {
        return match ($this) {
            self::OK    => lang('V pořádku', context: 'packs'),
            self::CHECK => lang('Zkontrolovat', context: 'packs'),
            self::BAD   => lang('Řešit hned', context: 'packs'),
        };
    }

    public function worse(self $other): self {
        $rank = static fn (self $s): int => match ($s) {
            self::OK    => 0,
            self::CHECK => 1,
            self::BAD   => 2,
        };
        return $rank($other) > $rank($this) ? $other : $this;
    }
}
