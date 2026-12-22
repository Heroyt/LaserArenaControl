<?php

declare(strict_types=1);

namespace App\Agent;

use App\Agent\State\AgentConnection;
use App\Devices\Device;
use DateTimeImmutable;

/**
 * The connection state of the agent of one system, as the UI shows it.
 */
final readonly class AgentStatus
{
    public const string NONE = 'none';
    public const string OFFLINE = 'offline';
    public const string ONLINE = 'online';

    public function __construct(
        public string            $state,
        public ?Device           $device = null,
        public ?AgentConnection  $connection = null,
        public ?DateTimeImmutable $lastSeenAt = null,
    ) {
    }

    public function isOnline(): bool {
        return $this->state === self::ONLINE;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array {
        $console = $this->connection?->state;
        return [
            'state'          => $this->state,
            'device'         => $this->device === null ? null : ['id' => $this->device->id, 'name' => $this->device->name],
            'lastSeenAt'     => $this->lastSeenAt?->format(DATE_ATOM),
            'agent'          => $this->connection?->agent,
            'machine'        => $this->connection?->machine,
            'consoleBuild'   => $this->connection?->console,
            'console'        => $console['console'] ?? null,
            'phase'          => $console['phase'] ?? null,
            'game'           => $console['game'] ?? null,
            'queue'          => $console['queue'] ?? null,
            'lastResult'     => $this->connection?->lastResult,
        ];
    }
}
