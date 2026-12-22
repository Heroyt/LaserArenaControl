<?php

declare(strict_types=1);

namespace Tests\Support\Agent;

use App\Devices\Device;
use App\Devices\DeviceStore;
use App\Devices\DeviceType;
use DateTimeImmutable;

final class InMemoryDeviceStore implements DeviceStore
{
    /** @var array<int, Device> */
    public array $devices = [];
    /** @var array<int, string> */
    public array $hashes = [];
    public int $touches = 0;
    private int $nextId = 1;

    public function insert(DeviceType $type, string $name, ?int $systemId, string $tokenHash, DateTimeImmutable $now): Device {
        $id = $this->nextId++;
        $this->hashes[$id] = $tokenHash;
        return $this->devices[$id] = new Device($id, $type, $name, $systemId, $now);
    }

    public function find(int $id): ?Device {
        return $this->devices[$id] ?? null;
    }

    public function findTokenHash(int $id): ?string {
        return $this->hashes[$id] ?? null;
    }

    public function findActiveForSystem(DeviceType $type, int $systemId): ?Device {
        foreach (array_reverse($this->devices) as $device) {
            if ($device->type === $type && $device->systemId === $systemId && ! $device->isRevoked()) {
                return $device;
            }
        }
        return null;
    }

    public function all(?DeviceType $type = null, bool $includeRevoked = false): array {
        return array_values(array_filter(
            $this->devices,
            static fn (Device $d): bool => ($type === null || $d->type === $type) && ($includeRevoked || ! $d->isRevoked()),
        ));
    }

    public function replaceTokenHash(int $id, string $tokenHash, DateTimeImmutable $now): void {
        $d = $this->devices[$id];
        $this->hashes[$id] = $tokenHash;
        $this->devices[$id] = new Device($d->id, $d->type, $d->name, $d->systemId, $d->createdAt, $now, $d->revokedAt, $d->lastSeenAt);
    }

    public function revoke(int $id, DateTimeImmutable $now): void {
        $d = $this->devices[$id];
        $this->devices[$id] = new Device($d->id, $d->type, $d->name, $d->systemId, $d->createdAt, $d->rotatedAt, $now, $d->lastSeenAt);
    }

    public function touchLastSeen(int $id, DateTimeImmutable $now): void {
        $d = $this->devices[$id];
        $this->touches++;
        $this->devices[$id] = new Device($d->id, $d->type, $d->name, $d->systemId, $d->createdAt, $d->rotatedAt, $d->revokedAt, $now);
    }
}
