<?php

declare(strict_types=1);

namespace App\Agent\Live;

/**
 * What the live feed of one system knows apart from any single game: which run of the agent is talking, how far its
 * numbering got (to tell a repeat from a new event and to count lost ones), the clients on the LMXlink bus and which
 * game is the current one.
 */
final readonly class LiveSystemState
{
    /**
     * @param list<mixed> $peers The clients on the bus, as the last `peers` event listed them
     * @param int $dropped Running total of events the agent discarded unsent in this run (the only way a hit is lost without a broken connection)
     * @param string|null $runningUntil The planned end of the game being played (console time), kept when the agent
     *                                  restarts: its new run joins the game without knowing when it ends
     * @param int $merged Running total of snapshots (`ranking`, `remaining`, `peers`) replaced by a newer one before they were sent (harmless)
     */
    public function __construct(
        public int     $systemId,
        public string  $run,
        public int     $lastSeq = 0,
        public int     $lostEvents = 0,
        public array   $peers = [],
        public ?int    $currentGameSeq = null,
        public ?string $updatedAt = null,
        public int     $dropped = 0,
        public int     $merged = 0,
        public ?string $runningUntil = null,
    ) {
    }

    /**
     * @param list<mixed>|null $peers
     */
    public function with(
        int    $lastSeq,
        int    $lostEvents,
        ?array $peers,
        ?int   $currentGameSeq,
        string $now,
        int    $dropped,
        int    $merged,
        ?string $runningUntil = null,
    ): self {
        return new self(
            $this->systemId,
            $this->run,
            $lastSeq,
            $lostEvents,
            $peers ?? $this->peers,
            $currentGameSeq,
            $now,
            $dropped,
            $merged,
            $runningUntil,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array {
        return [
            'systemId'       => $this->systemId,
            'run'            => $this->run,
            'lastSeq'        => $this->lastSeq,
            'lostEvents'     => $this->lostEvents,
            'peers'          => $this->peers,
            'currentGameSeq' => $this->currentGameSeq,
            'updatedAt'      => $this->updatedAt,
            'dropped'        => $this->dropped,
            'merged'         => $this->merged,
            'runningUntil'   => $this->runningUntil,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self {
        return new self(
            (int) ($data['systemId'] ?? 0),
            (string) ($data['run'] ?? ''),
            (int) ($data['lastSeq'] ?? 0),
            (int) ($data['lostEvents'] ?? 0),
            is_array($data['peers'] ?? null) ? array_values($data['peers']) : [],
            is_int($data['currentGameSeq'] ?? null) ? $data['currentGameSeq'] : null,
            is_string($data['updatedAt'] ?? null) ? $data['updatedAt'] : null,
            (int) ($data['dropped'] ?? 0),
            (int) ($data['merged'] ?? 0),
            is_string($data['runningUntil'] ?? null) ? $data['runningUntil'] : null,
        );
    }
}
