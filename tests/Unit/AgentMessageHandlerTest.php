<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\AgentStatus;
use App\Agent\AgentStatusReader;
use App\Agent\AgentSystem;
use App\Agent\Commands\AgentCommand;
use App\Agent\Commands\AgentCommandType;
use App\Agent\Live\InProcessLiveEventPublisher;
use App\Agent\Live\LiveEventIntake;
use App\Agent\Protocol\AgentMessageHandler;
use App\Devices\Device;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Tests\Support\Agent\FixedAgentSystems;
use Tests\Support\Agent\InMemoryAgentCommandQueue;
use Tests\Support\Agent\InMemoryAgentStateStore;
use Tests\Support\Agent\InMemoryDeviceStore;
use Tests\Support\Agent\InMemoryLiveStateStore;

final class AgentMessageHandlerTest extends TestCase
{
    private InMemoryAgentStateStore $store;
    private MockClock $clock;
    private AgentMessageHandler $handler;
    private Device $device;
    private InMemoryDeviceStore $devices;
    private InMemoryAgentCommandQueue $queue;
    private InMemoryLiveStateStore $live;

    protected function setUp(): void {
        $this->store = new InMemoryAgentStateStore();
        $this->clock = new MockClock('2026-12-22 10:00:00');
        $this->devices = new InMemoryDeviceStore();
        $this->queue = new InMemoryAgentCommandQueue();
        $this->live = new InMemoryLiveStateStore();
        $this->handler = new AgentMessageHandler(
            $this->store,
            new FixedAgentSystems([3 => new AgentSystem(3, 'Písek', 'evo6', '')]),
            $this->clock,
            new LockFactory(new InMemoryStore()),
            $this->queue,
            new LiveEventIntake($this->live, new InProcessLiveEventPublisher(), $this->clock, new LockFactory(new InMemoryStore())),
            heartbeatSeconds: 15,
        );
        $this->device = (new DeviceRegistry($this->devices, $this->clock))
            ->register(DeviceType::AGENT, 'Písek', 3)->device;
    }

    /**
     * @param array<string, mixed> $message
     */
    private static function line(array $message): string {
        return json_encode($message, JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * @return array<string, mixed>
     */
    private function hello(string $system = 'Písek'): array {
        $answers = $this->handler->handleBody(
            $this->device,
            self::line(['type' => 'hello', 'v' => 0, 'agent' => 'lac-agent 0.1.0', 'system' => $system, 'run' => '6f1c']),
        );
        self::assertCount(1, $answers);
        return $answers[0];
    }

    #[Test]
    public function hello_is_answered_with_a_welcome_and_opens_the_connection(): void {
        $welcome = $this->hello();

        self::assertSame('welcome', $welcome['type']);
        self::assertSame(0, $welcome['v']);
        self::assertSame(15, $welcome['heartbeatSeconds']);
        self::assertSame('2026-12-22T10:00:00.000Z', $welcome['time']);
        $connection = $this->store->connection($this->device->id);
        self::assertSame($welcome['session'], $connection?->session);
        self::assertSame('lac-agent 0.1.0', $connection?->agent);
    }

    #[Test]
    public function the_system_may_be_named_by_id_or_name_in_any_case(): void {
        self::assertSame('welcome', $this->hello('3')['type']);
        self::assertSame('welcome', $this->hello('PÍSEK')['type']);
    }

    #[Test]
    public function an_agent_cannot_speak_for_another_system(): void {
        $answer = $this->hello('Pardubice');

        self::assertSame(['type' => 'error', 'code' => 'invalid', 'message' => 'This token does not belong to that system.'], $answer);
        self::assertNull($this->store->connection($this->device->id));
    }

    #[Test]
    public function an_unknown_protocol_version_is_refused(): void {
        $answers = $this->handler->handleBody($this->device, self::line(['type' => 'hello', 'v' => 7, 'system' => 'Písek']));

        self::assertSame('unsupportedVersion', $answers[0]['code']);
    }

    #[Test]
    public function messages_before_hello_are_refused(): void {
        $answers = $this->handler->handleBody($this->device, self::line(['type' => 'state', 'console' => 'ARMED']));

        self::assertSame('invalid', $answers[0]['code']);
        self::assertNull($this->store->connection($this->device->id));
    }

    #[Test]
    public function a_ping_is_answered_with_a_pong_carrying_the_same_time(): void {
        $this->hello();

        $answers = $this->handler->handleBody($this->device, self::line(['type' => 'ping', 'at' => '2026-12-22T10:00:05.000Z']));

        self::assertSame([['type' => 'pong', 'at' => '2026-12-22T10:00:05.000Z']], $answers);
    }

    #[Test]
    public function the_last_state_is_kept_and_unknown_values_are_normalised(): void {
        $this->hello();
        $this->clock->sleep(5);

        $answers = $this->handler->handleBody(
            $this->device,
            self::line([
                'type' => 'state', 'at' => '2026-12-22T10:00:05.000Z', 'console' => 'EXPLODING', 'phase' => 'whatever',
                'game' => '0259.game', 'source' => 'bus', 'queue' => ['pending' => 2, 'rejected' => -1, 'extra' => 9],
                'unknownField' => 'dropped',
            ]),
        );

        self::assertSame([], $answers);
        $connection = $this->store->connection($this->device->id);
        self::assertSame(
            ['console' => 'UNKNOWN', 'at' => '2026-12-22T10:00:05.000Z', 'game' => '0259.game', 'source' => 'bus', 'queue' => ['pending' => 2, 'rejected' => 0]],
            $connection?->state,
        );
        self::assertSame('2026-12-22 10:00:05', $connection?->lastSeenAt->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function a_result_message_is_recorded_and_a_malformed_one_only_counts_as_a_sign_of_life(): void {
        $this->hello();

        $this->handler->handleBody($this->device, self::line(['type' => 'result', 'file' => '0259.game', 'hash' => 'abc', 'status' => 'rejected', 'error' => 'HTTP 422']));
        self::assertSame(
            ['file' => '0259.game', 'hash' => 'abc', 'status' => 'rejected', 'error' => 'HTTP 422'],
            $this->store->connection($this->device->id)?->lastResult,
        );

        $this->handler->handleBody($this->device, self::line(['type' => 'result', 'file' => '0260.game', 'status' => 'sideways']));
        self::assertSame('0259.game', $this->store->connection($this->device->id)?->lastResult['file'] ?? null);
    }

    #[Test]
    public function broken_lines_get_an_error_and_do_not_stop_the_rest(): void {
        $this->hello();

        $body = "not json\n\n" . self::line(['no' => 'type']) . self::line(['type' => 'mystery']) . self::line(['type' => 'ping', 'at' => 'x']);
        $answers = $this->handler->handleBody($this->device, $body);

        self::assertSame(['error', 'error', 'pong'], array_column($answers, 'type'));
        self::assertSame('invalid', $answers[0]['code']);
    }

    #[Test]
    public function a_reply_is_handed_to_the_caller_of_the_command(): void {
        $this->hello();

        $this->handler->handleBody(
            $this->device,
            self::line(['type' => 'reply', 'id' => 'c-1', 'ok' => false, 'code' => 'busy', 'message' => 'the console is playing', 'status' => 'PLAYING'])
            . self::line(['type' => 'reply', 'id' => 'c-2', 'ok' => 'yes'])
            . self::line(['type' => 'reply', 'ok' => true]),
        );

        self::assertSame(['c-1'], array_keys($this->queue->replies), 'a reply that does not parse is ignored');
        $reply = $this->queue->replies['c-1'];
        self::assertFalse($reply->ok);
        self::assertSame('busy: the console is playing', $reply->failureText());
        self::assertSame('PLAYING', $reply->status);
    }

    #[Test]
    public function a_new_hello_drops_the_commands_of_the_old_session(): void {
        $first = $this->hello()['session'];
        $this->queue->push($this->device->id, $first, new AgentCommand('c-1', AgentCommandType::START), 30);

        $second = $this->hello()['session'];

        self::assertNotSame($first, $second);
        self::assertSame($second, $this->handler->session($this->device));
        self::assertSame([], $this->queue->drain($this->device->id, $first));
    }

    #[Test]
    public function an_empty_poll_counts_as_a_sign_of_life_only_for_a_known_session(): void {
        self::assertFalse($this->handler->hasSession($this->device));
        $this->hello();
        self::assertTrue($this->handler->hasSession($this->device));
        $this->clock->sleep(20);

        $this->handler->touch($this->device);

        self::assertSame('2026-12-22 10:00:20', $this->store->connection($this->device->id)?->lastSeenAt->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function live_events_of_a_body_reach_the_game_state_of_the_run_of_the_hello(): void {
        $this->hello();

        $answers = $this->handler->handleBody(
            $this->device,
            self::line(['type' => 'liveEvent', 'seq' => 1, 'gameSeq' => 1, 'game' => '0259.game', 'event' => 'phase', 'data' => ['phase' => 'playing']])
            . self::line(['type' => 'liveEvent', 'seq' => 2, 'gameSeq' => 1, 'event' => 'hit', 'data' => ['t' => 4]])
            . self::line(['type' => 'liveEvent', 'seq' => 3, 'event' => 'sparkles', 'data' => []])
            . self::line(['type' => 'ping', 'at' => 'x']),
        );

        self::assertSame(['pong'], array_column($answers, 'type'));
        $game = $this->live->game(3, '6f1c', 1);
        self::assertSame('playing', $game?->phase);
        self::assertSame(1, $game?->hits);
    }

    #[Test]
    public function live_events_before_a_new_hello_belong_to_the_run_that_sent_them(): void {
        $this->hello();

        $this->handler->handleBody(
            $this->device,
            self::line(['type' => 'liveEvent', 'seq' => 1, 'gameSeq' => 1, 'event' => 'hit', 'data' => ['t' => 4]])
            . self::line(['type' => 'hello', 'v' => 0, 'system' => 'Písek', 'run' => 'second-run']),
        );

        self::assertSame(1, $this->live->game(3, '6f1c', 1)?->hits);
        self::assertNull($this->live->game(3, 'second-run', 1));
    }

    #[Test]
    public function live_events_before_hello_are_refused(): void {
        $answers = $this->handler->handleBody(
            $this->device,
            self::line(['type' => 'liveEvent', 'seq' => 1, 'gameSeq' => 1, 'event' => 'hit', 'data' => ['t' => 4]]),
        );

        self::assertSame('invalid', $answers[0]['code']);
        self::assertNull($this->live->system(3));
    }

    #[Test]
    public function the_agent_is_online_until_twice_the_heartbeat_has_passed(): void {
        $registry = new DeviceRegistry($this->devices, $this->clock);
        $reader = new AgentStatusReader($registry, $this->store, $this->clock, heartbeatSeconds: 15);

        self::assertSame(AgentStatus::OFFLINE, $reader->forSystem(3)->state, 'registered but never connected');
        self::assertSame(AgentStatus::NONE, $reader->forSystem(4)->state);

        $this->hello();
        self::assertSame(AgentStatus::ONLINE, $reader->forSystem(3)->state);

        $this->clock->sleep(30);
        self::assertSame(AgentStatus::ONLINE, $reader->forSystem(3)->state);

        $this->clock->sleep(1);
        $status = $reader->forSystem(3);
        self::assertSame(AgentStatus::OFFLINE, $status->state);
        self::assertSame('lac-agent 0.1.0', $status->toArray()['agent'], 'the last known facts stay for the UI');
    }
}
