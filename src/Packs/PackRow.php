<?php

declare(strict_types=1);

namespace App\Packs;

use App\GameModels\Vest;
use DateTimeImmutable;

/**
 * One pack of the overview.
 */
final readonly class PackRow
{
    /**
     * @param list<int> $history Its charge levels, oldest first
     * @param int $lost Games without its results in the last 30 days, or since its repair
     * @param int $dropoutGames Games with drop-outs in the same time
     * @param array{at: DateTimeImmutable, parts: string, note: string}|null $repair The newest repair
     */
    public function __construct(
        public Vest       $vest,
        public PackFacts  $facts,
        public PackStatus $status,
        public array      $history,
        public int        $lost,
        public int        $dropoutGames,
        public ?array     $repair,
        /** @var array{lastContact: DateTimeImmutable|null, batteryDate: DateTimeImmutable|null, cableDate: DateTimeImmutable|null, assemblyDate: DateTimeImmutable|null}|null What System Use says of it */
        public ?array     $console = null,
    ) {
    }
}
