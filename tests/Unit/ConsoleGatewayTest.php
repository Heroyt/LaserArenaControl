<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\AgentStatusReader;
use App\Agent\AgentSystem;
use App\Agent\Commands\AgentCommand;
use App\Agent\Commands\AgentCommandService;
use App\Agent\Commands\AgentReply;
use App\Agent\Live\LiveEventIntake;
use App\Agent\Protocol\AgentMessageHandler;
use App\Devices\Device;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use App\Models\System;
use App\Models\SystemType;
use App\Services\FeatureConfig;
use App\Tools\Console\AgentConsoleGateway;
use App\Tools\Console\ConsoleGatewayFactory;
use App\Tools\Console\GameLoadFileReader;
use App\Tools\Console\LmxTcpConsoleGateway;
use Lsr\Core\Config;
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
use Tests\Support\InProcessLiveEventPublisher;

final class ConsoleGatewayTest extends TestCase
{
    private InMemoryAgentCommandQueue $queue;
    private MockClock $clock;
    private DeviceRegistry $registry;
    private AgentMessageHandler $handler;
    private AgentStatusReader $status;
    private AgentCommandService $commands;
    private System $system;
    private ?string $loadFile = null;

    protected function setUp(): void {
        $this->queue = new InMemoryAgentCommandQueue();
        $this->clock = new MockClock('2026-12-22 10:00:00');
        $state = new InMemoryAgentStateStore();
        $this->registry = new DeviceRegistry(new InMemoryDeviceStore(), $this->clock);
        $this->status = new AgentStatusReader($this->registry, $state, $this->clock, 15);
        $this->commands = new AgentCommandService($this->registry, $this->status, $this->queue);
        $this->handler = new AgentMessageHandler(
            $state,
            new FixedAgentSystems([3 => new AgentSystem(3, 'Písek', 'evo6', '')]),
            $this->clock,
            new LockFactory(new InMemoryStore()),
            $this->queue,
            new LiveEventIntake(new InMemoryLiveStateStore(), new InProcessLiveEventPublisher(), $this->clock, new LockFactory(new InMemoryStore())),
        );
        $this->system = new System();
        $this->system->id = 3;
        $this->system->name = 'Písek';
        $this->system->type = SystemType::EVO6;
        $this->system->systemIp = '10.0.0.5';
    }

    private function registerAndConnect(): void {
        $device = $this->registry->register(DeviceType::AGENT, 'Písek', 3)->device;
        $this->handler->handleBody($device, json_encode(['type' => 'hello', 'v' => 0, 'system' => '3', 'run' => 'r']) . "\n");
        $this->device = $device;
    }

    private Device $device;

    private function gateway(): AgentConsoleGateway {
        $reader = new class ($this) extends GameLoadFileReader {
            public function __construct(private readonly ConsoleGatewayTest $test) {
            }

            public function read(System $system): ?string {
                return $this->test->loadFileContent();
            }
        };
        return new AgentConsoleGateway($this->system, $this->commands, $this->status, $reader);
    }

    public function loadFileContent(): ?string {
        return $this->loadFile;
    }

    private function factory(bool $feature): ConsoleGatewayFactory {
        $config = $this->createStub(Config::class);
        $config->method('getConfig')->willReturn($feature ? ['FEATURE_AGENTCONTROL' => 'true'] : []);
        return new ConsoleGatewayFactory(
            new FeatureConfig($config),
            $this->registry,
            $this->commands,
            $this->status,
            new GameLoadFileReader(),
        );
    }

    #[Test]
    public function a_load_carries_the_mode_and_the_load_file(): void {
        $this->registerAndConnect();
        $this->loadFile = "SITE{1,2,EVO-6 MAXX}#\nGROUP{...}#";
        $this->queue->answer = static fn (AgentCommand $c): AgentReply => new AgentReply($c->id, true);

        $answer = $this->gateway()->load('3-team-csgo');

        self::assertSame('ok', $answer);
        $command = $this->queue->pushed[0];
        self::assertSame('load', $command->type->value);
        self::assertSame('3-team-csgo', $command->params['mode']);
        self::assertSame('0000.game', $command->params['gameFile']);
        self::assertSame($this->loadFile, base64_decode($command->params['game'], true));
    }

    #[Test]
    public function a_load_without_a_load_file_carries_only_the_mode(): void {
        $this->registerAndConnect();
        $this->queue->answer = static fn (AgentCommand $c): AgentReply => new AgentReply($c->id, true);
        $this->loadFile = null;

        $this->gateway()->loadStart('m');

        self::assertSame('loadStart', $this->queue->pushed[0]->type->value);
        self::assertSame(['mode' => 'm'], $this->queue->pushed[0]->params);
    }

    #[Test]
    public function the_load_file_is_read_from_the_load_directory_and_only_when_it_fits_a_command(): void {
        $dir = sys_get_temp_dir() . '/lac-load-' . bin2hex(random_bytes(4)) . '/';
        mkdir($dir);
        $this->system->gameLoadDir = $dir;
        $reader = new GameLoadFileReader();
        try {
            self::assertNull($reader->read($this->system), 'no file yet');

            file_put_contents($dir . '0000.game', 'SITE{1}#');
            self::assertSame('SITE{1}#', $reader->read($this->system));

            file_put_contents($dir . '0000.game', str_repeat('x', GameLoadFileReader::MAX_BYTES + 1));
            self::assertNull($reader->read($this->system), 'too large for one command line');
        } finally {
            @unlink($dir . '0000.game');
            @rmdir($dir);
        }
    }

    #[Test]
    public function a_command_the_console_refused_answers_with_its_reason_not_ok(): void {
        $this->registerAndConnect();
        $this->queue->answer = static fn (AgentCommand $c): AgentReply => new AgentReply($c->id, false, 'busy', 'the console is playing');

        self::assertSame('busy: the console is playing', $this->gateway()->start());
        self::assertSame('busy: the console is playing', $this->gateway()->end());
    }

    #[Test]
    public function the_status_comes_from_the_last_state_while_it_is_fresh_and_from_a_command_after(): void {
        $this->registerAndConnect();
        $this->handler->handleBody($this->device, json_encode(['type' => 'state', 'console' => 'ARMED']) . "\n");
        $this->queue->answer = static fn (AgentCommand $c): AgentReply => new AgentReply($c->id, true, status: 'PLAYING');

        self::assertSame('ARMED', $this->gateway()->status());
        self::assertSame([], $this->queue->pushed, 'no round trip for a fresh state');

        $this->clock->sleep(25); // still online (30 s), but the state is a heartbeat old: take it as fresh
        self::assertSame('ARMED', $this->gateway()->status());

        $this->handler->handleBody($this->device, json_encode(['type' => 'ping', 'at' => 'x']) . "\n");
        $this->clock->sleep(25); // online by the ping, but the state is 50 s old
        self::assertSame('PLAYING', $this->gateway()->status());
        self::assertSame('status', $this->queue->pushed[0]->type->value);
    }

    #[Test]
    public function only_a_download_the_agent_calls_running_needs_no_decision(): void {
        $this->registerAndConnect();
        $state = function (?string $download, string $console = 'DOWNLOAD'): string {
            $message = ['type' => 'state', 'console' => $console];
            if ($download !== null) {
                $message['download'] = $download;
            }
            $this->handler->handleBody($this->device, json_encode($message, JSON_THROW_ON_ERROR) . "\n");
            return $this->gateway()->status();
        };

        self::assertSame('DOWNLOADING', $state('running'));
        self::assertSame('DOWNLOAD', $state('question'));
        self::assertSame('DOWNLOAD', $state(null), 'an agent that does not say keeps the dialog');
        self::assertSame('STANDBY', $state('running', 'STANDBY'));
    }

    #[Test]
    public function the_tcp_control_app_stays_the_default(): void {
        $this->registerAndConnect();

        self::assertInstanceOf(LmxTcpConsoleGateway::class, $this->factory(false)->forSystem($this->system));
    }

    #[Test]
    public function the_agent_is_used_only_with_the_feature_on_and_an_agent_registered_for_the_system(): void {
        self::assertInstanceOf(LmxTcpConsoleGateway::class, $this->factory(true)->forSystem($this->system), 'no agent registered');

        $this->registerAndConnect();
        self::assertInstanceOf(AgentConsoleGateway::class, $this->factory(true)->forSystem($this->system));
    }

    #[Test]
    public function a_system_with_neither_an_agent_nor_an_ip_has_no_gateway(): void {
        $this->system->systemIp = '';

        self::assertNull($this->factory(true)->forSystem($this->system));
        self::assertNull($this->factory(false)->forSystem($this->system));
    }
}
