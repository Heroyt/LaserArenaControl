<?php

declare(strict_types=1);

namespace App\Devices;

use DateTimeImmutable;
use DateTimeInterface;
use Dibi\Row;
use Dibi\UniqueConstraintViolationException;
use Lsr\Db\DB;
use RuntimeException;

readonly class DibiDeviceStore implements DeviceStore
{
    public const string TABLE = 'devices';

    public function insert(
        DeviceType        $type,
        string            $name,
        ?int              $systemId,
        string            $tokenHash,
        DateTimeImmutable $now,
    ): Device {
        try {
            DB::insert(
                self::TABLE,
                [
                    'type'       => $type->value,
                    'name'       => $name,
                    'id_system'  => $systemId,
                    'token_hash' => $tokenHash,
                    'created_at' => $now,
                ],
            );
        } catch (UniqueConstraintViolationException $e) {
            // The unique index over the active agent of a system: another registration won the race.
            throw new DeviceRegistryException(sprintf('System %d already has an active agent.', $systemId ?? 0), previous: $e);
        }
        $device = $this->find(DB::getInsertId());
        if ($device === null) {
            throw new RuntimeException('Failed to load the registered device.');
        }
        return $device;
    }

    public function find(int $id): ?Device {
        $row = DB::select(self::TABLE, '*')->where('[id_device] = %i', $id)->fetch(cache: false);
        return $row === null ? null : $this->fromRow($row);
    }

    public function findTokenHash(int $id): ?string {
        $hash = DB::select(self::TABLE, '[token_hash]')->where('[id_device] = %i', $id)->fetchSingle(cache: false);
        return is_string($hash) ? $hash : null;
    }

    public function findActiveForSystem(DeviceType $type, int $systemId): ?Device {
        $row = DB::select(self::TABLE, '*')
            ->where('[type] = %s AND [id_system] = %i AND [revoked_at] IS NULL', $type->value, $systemId)
            ->orderBy('id_device')
            ->desc()
            ->fetch(cache: false);
        return $row === null ? null : $this->fromRow($row);
    }

    public function all(?DeviceType $type = null, bool $includeRevoked = false): array {
        $query = DB::select(self::TABLE, '*')->where('1 = 1');
        if ($type !== null) {
            $query->where('[type] = %s', $type->value);
        }
        if ( ! $includeRevoked) {
            $query->where('[revoked_at] IS NULL');
        }
        $devices = [];
        foreach ($query->orderBy('id_device')->fetchAll(cache: false) as $row) {
            $devices[] = $this->fromRow($row);
        }
        return $devices;
    }

    public function replaceTokenHash(int $id, string $tokenHash, DateTimeImmutable $now): void {
        DB::update(self::TABLE, ['token_hash' => $tokenHash, 'rotated_at' => $now], ['id_device = %i', $id]);
    }

    public function revoke(int $id, DateTimeImmutable $now): void {
        DB::update(self::TABLE, ['revoked_at' => $now], ['id_device = %i AND revoked_at IS NULL', $id]);
    }

    public function touchLastSeen(int $id, DateTimeImmutable $now): void {
        DB::update(self::TABLE, ['last_seen_at' => $now], ['id_device = %i', $id]);
    }

    /**
     * @param Row|array<string, mixed> $row
     */
    private function fromRow(Row|array $row): Device {
        return new Device(
            (int) $row['id_device'],
            DeviceType::from((string) $row['type']),
            (string) $row['name'],
            $row['id_system'] === null ? null : (int) $row['id_system'],
            $this->date($row['created_at']) ?? new DateTimeImmutable(),
            $this->date($row['rotated_at']),
            $this->date($row['revoked_at']),
            $this->date($row['last_seen_at']),
        );
    }

    private function date(mixed $value): ?DateTimeImmutable {
        return match (true) {
            $value === null => null,
            $value instanceof DateTimeImmutable => $value,
            $value instanceof DateTimeInterface => DateTimeImmutable::createFromInterface($value),
            default => new DateTimeImmutable((string) $value),
        };
    }
}
