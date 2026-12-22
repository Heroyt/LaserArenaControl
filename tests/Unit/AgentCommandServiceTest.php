<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\AgentStatusReader;
use App\Agent\AgentSystem;
use App\Agent\Commands\AgentCommand;
use App\Agent\Commands\AgentCommandService;
use App\Agent\Commands\AgentCommandType;
use App\Agent\Commands\AgentReply;
use App\Agent\Commands\AgentUnavailableException;
use App\Agent\Protocol\AgentMessageHandler;
use App\Devices\Device;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use App\Exceptions\ConnectionTimeoutException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Tests\Support\Agent\FixedAgentSystems;
use Tests\Support\Agent\InMemoryAgentCommandQueue;
use Tests\Support\Agent\InMemoryAgentStateStore;
use Tests\Support\Agent\InMemoryDeviceStore;

final class AgentCommandServiceTest extends TestCase
{
    private InMemoryAgentCommandQueue $queue;
    private InMemoryAgentStateStore $state;
    private InMemoryDeviceStore $devices;
    private MockClock $clock;
    private AgentCommandService $service;
    private AgentMessageHandler $handler;
    private Device $device;

    protected function setUp(): void {
        $this->queue = new InMemoryAgentCommandQueue();
        $this->state = new InMemoryAgentStateStore();
        $this->devices = new InMemoryDeviceStore();
        $this->clock = new MockClock('2026-12-22 10:00:00');
        $registry = new DeviceRegistry($this->devices, $this->clock);
        $this->service = new AgentCommandService(
            $registry,
            new AgentStatusReader($registry, $this->state, $this->clock, 15),
            $this->queue,
        );
        $this->handler = new AgentMessageHandler(
            $this->state,
            new FixedAgentSystems([3 => new AgentSystem(3, 'Písek', 'evo6', '')]),
            $this->clock,
            new LockFactory(new InMemoryStore()),
            $this->queue,
        );
        $this->device = $registry->register(DeviceType::AGENT, 'Písek', 3)->device;
    }

    private function connect(): void {
        $this->handler->handleBody($this->device, json_encode(['type' => 'hello', 'v' => 0, 'system' => 'Písek', 'run' => 'r1']) . "\n");
    }

    #[Test]
    public function a_command_is_queued_for_the_agent_and_its_reply_returned(): void {
        $this->connect();
        $this->queue->answer = static fn (AgentCommand $c): AgentReply => new AgentReply($c->id, true, status: 'ARMED');

        $reply = $this->service->send(3, AgentCommandType::LOAD, ['mode' => '3-team-csgo']);

        self::assertTrue($reply->ok);
        self::assertSame('ARMED', $reply->status);
        self::assertCount(1, $this->queue->pushed);
        self::assertSame(
            ['type' => 'load', 'id' => $this->queue->pushed[0]->id, 'mode' => '3-team-csgo'],
            $this->queue->pushed[0]->toMessage(),
        );
        self::assertMatchesRegularExpression('/^c-[0-9a-f]{16}$/', $this->queue->pushed[0]->id);
    }

    #[Test]
    public function a_system_without_an_agent_gets_no_command(): void {
        $this->expectException(AgentUnavailableException::class);
        $this->service->send(4, AgentCommandType::START);
    }

    #[Test]
    public function an_agent_that_is_offline_gets_no_command_that_would_only_wait_for_its_timeout(): void {
        try {
            $this->service->send(3, AgentCommandType::START); // never said hello
            self::fail('A command was sent to an agent that never connected.');
        } catch (AgentUnavailableException) {
        }

        $this->connect();
        $this->clock->sleep(AgentMessageHandler::OFFLINE_AFTER_HEARTBEATS * 15 + 1);
        $this->expectException(AgentUnavailableException::class);
        $this->service->send(3, AgentCommandType::START);
        self::assertSame([], $this->queue->pushed);
    }

    #[Test]
    public function an_agent_that_does_not_answer_ends_in_a_timeout(): void {
        $this->connect();

        try {
            $this->service->send(3, AgentCommandType::STATUS);
            self::fail('No timeout.');
        } catch (ConnectionTimeoutException $e) {
            self::assertSame(3, $e->timeout, 'the status command waits 3 s like LMXController');
        }
    }

    /**
     * @return iterable<string, array{AgentCommandType, int}>
     */
    public static function timeouts(): iterable {
        yield 'status' => [AgentCommandType::STATUS, 3];
        yield 'load' => [AgentCommandType::LOAD, 30];
        yield 'start' => [AgentCommandType::START, 30];
        yield 'retry' => [AgentCommandType::RETRY_DOWNLOAD, 30];
    }

    #[Test]
    #[DataProvider('timeouts')]
    public function the_timeouts_are_the_old_ones_of_lmx_controller(AgentCommandType $type, int $seconds): void {
        self::assertSame($seconds, $type->timeoutSeconds());
    }

    #[Test]
    public function a_reply_that_names_no_known_status_keeps_no_status(): void {
        $reply = AgentReply::fromMessage(['type' => 'reply', 'id' => 'c-1', 'ok' => true, 'status' => 'FLYING']);

        self::assertNotNull($reply);
        self::assertNull($reply->status);
        self::assertNull(AgentReply::fromMessage(['id' => '', 'ok' => true]));
    }
}
