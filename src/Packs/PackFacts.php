<?php

declare(strict_types=1);

namespace App\Packs;

use DateTimeImmutable;

/**
 * What LAC knows of one pack.
 */
final readonly class PackFacts
{
    /**
     * @param int|null $level The charge level (0 to 9) the console has for the pack, the last one it reported
     * @param DateTimeImmutable|null $readAt When LAC first saw that level
     * @param DateTimeImmutable|null $resultsAt End of the last game whose results the pack sent
     * @param DateTimeImmutable|null $lostAt End of the last game whose results it did not send
     * @param DateTimeImmutable|null $startedAt Start of the last imported game the pack was in
     * @param int $dropouts Drop-outs in the last game the pack had any
     * @param DateTimeImmutable|null $dropoutAt The last of them
     * @param DateTimeImmutable|null $chargedAt The staff said it was charged
     * @param DateTimeImmutable|null $repairedAt The staff said it was repaired
     * @param int $lostCount Games without its results in the last 30 days, since its repair
     * @param DateTimeImmutable|null $playedAt End of the last imported game the pack was in
     * @param DateTimeImmutable|null $lastContact When the console last heard from it (System Use)
     * @param DateTimeImmutable|null $contactReadAt When the console's System Use was read last
     */
    public function __construct(
        public ?int               $level = null,
        public ?DateTimeImmutable $readAt = null,
        public ?DateTimeImmutable $resultsAt = null,
        public ?DateTimeImmutable $lostAt = null,
        public ?DateTimeImmutable $startedAt = null,
        public int                $dropouts = 0,
        public ?DateTimeImmutable $dropoutAt = null,
        public ?DateTimeImmutable $chargedAt = null,
        public ?DateTimeImmutable $repairedAt = null,
        public int                $lostCount = 0,
        public ?DateTimeImmutable $playedAt = null,
        public ?DateTimeImmutable $lastContact = null,
        public ?DateTimeImmutable $contactReadAt = null,
    ) {
    }

    /** The last moment the level is known to have been right: when it was read, or a later game it was sent with. */
    public function levelAt(): ?DateTimeImmutable {
        return $this->level === null ? null : max($this->readAt, $this->resultsAt);
    }
}
