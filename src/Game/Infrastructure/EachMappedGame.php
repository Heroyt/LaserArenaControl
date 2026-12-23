<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Closure;
use Lsr\LgDomain\Migration\MappedGame;
use Lsr\LgDomain\Migration\MappedGameStage;

/** Calls a function for every game the migration maps, before the other stages work on it. */
final readonly class EachMappedGame implements MappedGameStage
{
    /** @param Closure(): void $call */
    public function __construct(private Closure $call) {
    }

    public function process(MappedGame $mapped): void {
        ($this->call)();
    }
}
