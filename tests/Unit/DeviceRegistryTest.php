<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Devices\DeviceRegistry;
use App\Devices\DeviceRegistryException;
use App\Devices\DeviceType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Tests\Support\Agent\InMemoryDeviceStore;

final class DeviceRegistryTest extends TestCase
{
    private InMemoryDeviceStore $store;
    private MockClock $clock;
    private DeviceRegistry $registry;

    protected function setUp(): void {
        $this->store = new InMemoryDeviceStore();
        $this->clock = new MockClock('2026-12-22 10:00:00');
        $this->registry = new DeviceRegistry($this->store, $this->clock);
    }

    #[Test]
    public function the_issued_token_authenticates_its_device_and_only_its_hash_is_stored(): void {
        $issued = $this->registry->register(DeviceType::AGENT, 'Písek', 3);

        $device = $this->registry->authenticate($issued->token);

        self::assertNotNull($device);
        self::assertSame($issued->device->id, $device->id);
        self::assertSame(3, $device->systemId);
        self::assertStringNotContainsString(explode('.', $issued->token)[1], $this->store->hashes[$device->id]);
        self::assertSame(64, strlen($this->store->hashes[$device->id]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badTokens(): iterable {
        yield 'empty' => [''];
        yield 'no secret' => ['1.'];
        yield 'not a token' => ['hello'];
        yield 'unknown device' => ['99.' . str_repeat('a', 43)];
        yield 'wrong secret' => ['1.' . str_repeat('a', 43)];
        yield 'secret too long' => ['1.' . str_repeat('a', 44)];
    }

    #[Test]
    #[DataProvider('badTokens')]
    public function a_token_that_was_not_issued_is_refused(string $token): void {
        $this->registry->register(DeviceType::AGENT, 'Písek', 3);

        self::assertNull($this->registry->authenticate($token));
    }

    #[Test]
    public function the_secret_of_another_device_does_not_open_this_one(): void {
        $first = $this->registry->register(DeviceType::AGENT, 'A', 1);
        $second = $this->registry->register(DeviceType::AGENT, 'B', 2);

        $crossed = $first->device->id . '.' . explode('.', $second->token)[1];

        self::assertNull($this->registry->authenticate($crossed));
    }

    #[Test]
    public function rotating_replaces_the_token_at_once(): void {
        $issued = $this->registry->register(DeviceType::AGENT, 'Písek', 3);

        $rotated = $this->registry->rotate($issued->device->id);

        self::assertNull($this->registry->authenticate($issued->token));
        self::assertSame($issued->device->id, $this->registry->authenticate($rotated->token)?->id);
        self::assertNotNull($rotated->device->rotatedAt);
    }

    #[Test]
    public function a_revoked_device_is_refused_and_frees_its_system(): void {
        $issued = $this->registry->register(DeviceType::AGENT, 'Písek', 3);

        $this->registry->revoke($issued->device->id);

        self::assertNull($this->registry->authenticate($issued->token));
        self::assertNull($this->registry->agentForSystem(3));
        $replacement = $this->registry->register(DeviceType::AGENT, 'Písek 2', 3);
        self::assertSame($replacement->device->id, $this->registry->agentForSystem(3)?->id);
        self::assertCount(1, $this->registry->list(DeviceType::AGENT));
        self::assertCount(2, $this->registry->list(DeviceType::AGENT, includeRevoked: true));
    }

    #[Test]
    public function a_revoked_device_cannot_be_rotated(): void {
        $issued = $this->registry->register(DeviceType::AGENT, 'Písek', 3);
        $this->registry->revoke($issued->device->id);

        $this->expectException(DeviceRegistryException::class);
        $this->registry->rotate($issued->device->id);
    }

    #[Test]
    public function a_system_has_one_active_agent(): void {
        $this->registry->register(DeviceType::AGENT, 'Písek', 3);

        $this->expectException(DeviceRegistryException::class);
        $this->registry->register(DeviceType::AGENT, 'Another', 3);
    }

    #[Test]
    public function an_agent_needs_a_system_and_a_device_needs_a_name(): void {
        try {
            $this->registry->register(DeviceType::AGENT, 'Písek');
            self::fail('An agent without a system was registered.');
        } catch (DeviceRegistryException) {
        }

        $this->expectException(DeviceRegistryException::class);
        $this->registry->register(DeviceType::AGENT, '  ', 3);
    }

    #[Test]
    public function the_last_seen_time_is_written_at_most_once_a_minute(): void {
        $issued = $this->registry->register(DeviceType::AGENT, 'Písek', 3);

        $this->registry->authenticate($issued->token);
        $this->registry->authenticate($issued->token);
        self::assertSame(1, $this->store->touches);

        $this->clock->sleep(DeviceRegistry::LAST_SEEN_RESOLUTION_SECONDS);
        $this->registry->authenticate($issued->token);

        self::assertSame(2, $this->store->touches);
    }
}
