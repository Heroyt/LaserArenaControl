<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Agent\AgentStatusReader;
use App\Agent\Commands\AgentCommand;
use App\Agent\Commands\AgentCommandQueue;
use App\Agent\Commands\AgentCommandService;
use App\Agent\Commands\AgentCommandType;
use App\Agent\Commands\AgentReply;
use App\Agent\Commands\RedisAgentCommandQueue;
use App\Agent\Protocol\AgentMessageHandler;
use App\Core\App;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use App\Devices\IssuedToken;
use App\Http\Controllers\GameControl;
use App\Models\System;
use App\Services\FeatureConfig;
use App\Tools\Console\ConsoleGatewayFactory;
use App\Tools\Console\GameLoadFileReader;
use Lsr\Core\Config;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Redis;
use Spiral\RoadRunner\Metrics\Metrics;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Tests\Support\Agent\InMemoryAgentCommandQueue;
use Tests\Support\InProcessClient;

/**
 * The command API (LAC-34) through the real application and Redis: commands reach the agent in the answer of its long
 * poll, its replies reach the caller, and `GameControl` drives the console through the agent when the feature is on.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`.
 */
final class AgentCommandsTest extends TestCase
{
    private const int SYSTEM_ID = 1;

    private IssuedToken $agent;
    private Redis $redis;
    private AgentCommandQueue $queue;
    /** @var array<string, object> */
    private array $restore = [];

    protected function setUp(): void {
        System::get(self::SYSTEM_ID);
        $registry = App::getServiceByType(DeviceRegistry::class);
        self::assertInstanceOf(DeviceRegistry::class, $registry);
        $redis = App::getServiceByType(Redis::class);
        self::assertInstanceOf(Redis::class, $redis);
        $queue = App::getServiceByType(AgentCommandQueue::class);
        self::assertInstanceOf(AgentCommandQueue::class, $queue);
        $this->redis = $redis;
        $this->queue = $queue;
        $this->agent = $registry->register(DeviceType::AGENT, 'commands test', self::SYSTEM_ID);
    }

    protected function tearDown(): void {
        $container = App::getContainer();
        foreach ($this->restore as $name => $service) {
            $container->removeService($name);
            $container->addService($name, $service);
        }
        $this->restore = [];
        $id = $this->agent->device->id;
        $this->redis->del(array_merge($this->redis->keys('lac:agent:' . $id . ':commands:*'), ['lac:agent:' . $id . ':connection']));
        DB::delete('devices', ['id_device = %i', $id]);
    }

    #[Test]
    public function a_poll_without_a_session_is_not_held(): void {
        $started = microtime(true);

        $response = $this->poll('?wait=10');

        self::assertLessThan(2.0, microtime(true) - $started, 'a device that never said hello must not hold a worker');
        self::assertStringContainsString('"code":"invalid"', (string) $response->getBody());
    }

    #[Test]
    public function a_queued_command_comes_in_the_answer_of_the_poll(): void {
        $this->hello();
        $this->queue->push($this->agent->device->id, $this->session(), new AgentCommand('c-1', AgentCommandType::LOAD, ['mode' => 'solo', 'game' => 'QQ==']), 30);

        $started = microtime(true);
        $response = $this->poll('?wait=10');

        self::assertLessThan(2.0, microtime(true) - $started, 'a queued command is not waited for');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            [['type' => 'load', 'id' => 'c-1', 'mode' => 'solo', 'game' => 'QQ==']],
            self::lines($response),
        );
        self::assertSame('', (string) $this->poll('')->getBody(), 'delivered once');
    }

    #[Test]
    public function a_poll_with_nothing_to_say_is_held_for_the_wait_and_answers_empty(): void {
        $this->hello();

        $started = microtime(true);
        $response = $this->poll('?wait=1');
        $took = microtime(true) - $started;

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertGreaterThan(0.8, $took);
        self::assertLessThan(3.0, $took);
    }

    #[Test]
    public function the_heartbeat_gets_the_commands_with_its_pong(): void {
        $this->hello();
        $this->queue->push($this->agent->device->id, $this->session(), new AgentCommand('c-2', AgentCommandType::START), 30);

        $response = $this->send(['type' => 'ping', 'at' => 'x']);

        self::assertSame(['pong', 'start'], array_column(self::lines($response), 'type'));
    }

    #[Test]
    public function a_new_hello_drops_the_commands_of_the_old_session(): void {
        $this->hello();
        $old = $this->session();
        $this->queue->push($this->agent->device->id, $old, new AgentCommand('c-3', AgentCommandType::START), 30);

        $this->hello();

        self::assertNotSame($old, $this->session());
        self::assertSame('', (string) $this->poll('')->getBody());
        self::assertSame([], $this->queue->drain($this->agent->device->id, $old));
    }

    #[Test]
    public function a_command_for_the_new_session_is_not_taken_by_a_poll_of_the_old_one(): void {
        $this->hello();
        $old = $this->session();
        $id = $this->agent->device->id;

        // The agent reconnects while its old poll still waits: another process plays the `hello` of the new session
        // (it ends the old one) and then queues the first command for it. It touches only its own Redis connection and
        // ends without the shutdown of the inherited database connection.
        $pid = pcntl_fork();
        self::assertNotSame(-1, $pid);
        if ($pid === 0) {
            try {
                usleep(400000);
                $other = new Redis();
                $redis = App::getContainer()->getParameter('redis');
                $other->connect($redis['host'], $redis['port']);
                $queue = new RedisAgentCommandQueue($other, new NativeClock());
                $queue->release($id, $old);
                $queue->push($id, 's-new', new AgentCommand('c-first', AgentCommandType::START), 30);
            } finally {
                posix_kill(posix_getpid(), SIGKILL);
            }
        }

        $started = microtime(true);
        $stale = $this->queue->drain($id, $old, 10);
        $took = microtime(true) - $started;
        pcntl_waitpid($pid, $status);

        self::assertSame([], $stale, 'the poll of the old session ends empty');
        self::assertLessThan(3.0, $took, 'and it ends when the session does, not at its timeout');
        self::assertSame(['c-first'], array_map(static fn (AgentCommand $c): string => $c->id, $this->queue->drain($id, 's-new')));
        $this->redis->del($this->redis->keys('lac:agent:' . $id . ':commands:*'));
    }

    #[Test]
    public function a_request_with_a_body_is_answered_at_once_whatever_its_wait(): void {
        $this->hello();

        $started = microtime(true);
        $response = $this->post('?wait=20', json_encode(['type' => 'state', 'console' => 'ARMED']) . "\n");

        self::assertLessThan(2.0, microtime(true) - $started);
        self::assertSame('', (string) $response->getBody());
    }

    #[Test]
    public function a_command_nobody_waits_for_any_more_is_not_handed_out(): void {
        $clock = new MockClock('2026-12-22 10:00:00');
        $queue = new RedisAgentCommandQueue($this->redis, $clock);
        $id = $this->agent->device->id;
        $queue->push($id, 's', new AgentCommand('c-old', AgentCommandType::START), 30);
        $queue->push($id, 's', new AgentCommand('c-new', AgentCommandType::END), 120);

        $clock->sleep(60);

        self::assertSame(['c-new'], array_map(static fn (AgentCommand $c): string => $c->id, $queue->drain($id, 's')));
    }

    #[Test]
    public function a_command_is_dropped_in_the_second_its_caller_gave_up(): void {
        $clock = new MockClock('2026-12-22 10:00:00.900');
        $queue = new RedisAgentCommandQueue($this->redis, $clock);
        $id = $this->agent->device->id;
        $queue->push($id, 's', new AgentCommand('c-edge', AgentCommandType::START), 30);

        // The caller waited until 10:00:30.900. At 10:00:30.950 it has gone, though the whole second (30) equals `until`.
        $clock->sleep(30.05);

        self::assertSame([], $queue->drain($id, 's'));

        $queue->push($id, 's', new AgentCommand('c-fresh', AgentCommandType::START), 30);
        $clock->sleep(28.0);
        self::assertSame(['c-fresh'], array_map(static fn (AgentCommand $c): string => $c->id, $queue->drain($id, 's')), 'one still waited for is handed out');
    }

    #[Test]
    public function a_waiting_poll_wakes_when_a_command_is_queued(): void {
        $id = $this->agent->device->id;
        $queue = new RedisAgentCommandQueue($this->redis, App::getServiceByType(ClockInterface::class));

        // A second process queues the command after a while. It touches nothing but its own Redis connection and
        // ends without running the shutdown of the inherited database connection.
        $pid = pcntl_fork();
        self::assertNotSame(-1, $pid);
        if ($pid === 0) {
            try {
                usleep(400000);
                $other = new Redis();
                $redis = App::getContainer()->getParameter('redis');
                $other->connect($redis['host'], $redis['port']);
                (new RedisAgentCommandQueue($other, new NativeClock()))->push($id, 's', new AgentCommand('c-wake', AgentCommandType::END), 30);
            } finally {
                posix_kill(posix_getpid(), SIGKILL);
            }
        }

        $started = microtime(true);
        $commands = $queue->drain($id, 's', 10);
        $took = microtime(true) - $started;
        pcntl_waitpid($pid, $status);

        self::assertSame(['c-wake'], array_map(static fn (AgentCommand $c): string => $c->id, $commands));
        self::assertGreaterThan(0.3, $took);
        self::assertLessThan(3.0, $took, 'the wait ends when the command arrives, not at the timeout');
        $this->redis->del($this->redis->keys('lac:agent:' . $id . ':commands:*'));
    }

    #[Test]
    public function the_reply_of_the_agent_reaches_the_caller_of_the_command(): void {
        $this->hello();

        $this->send(['type' => 'reply', 'id' => 'c-9', 'ok' => false, 'code' => 'busy', 'message' => 'playing', 'status' => 'PLAYING']);

        $reply = $this->queue->awaitReply('c-9', 1);
        self::assertNotNull($reply);
        self::assertFalse($reply->ok);
        self::assertSame('busy', $reply->code);
        self::assertSame('PLAYING', $reply->status);
        self::assertNull($this->queue->awaitReply('c-9', 1), 'a reply is taken once');
    }

    #[Test]
    public function game_control_drives_the_console_through_the_agent_when_the_feature_is_on(): void {
        $this->hello();
        $this->send(['type' => 'state', 'console' => 'ARMED']);
        $fake = new InMemoryAgentCommandQueue();
        $fake->answer = static fn (AgentCommand $c): AgentReply => $c->type === AgentCommandType::END
            ? new AgentReply($c->id, false, 'busy', 'the console is downloading')
            : new AgentReply($c->id, true);
        $this->useGateways(true, $fake);

        $status = InProcessClient::send('GET', '/control/status/' . self::SYSTEM_ID);
        self::assertSame(200, $status->getStatusCode());
        self::assertSame('ARMED', json_decode((string) $status->getBody(), true)['values']['status'] ?? $status->getBody()->__toString());
        self::assertSame([], $fake->pushed, 'the fresh state answers the status');

        $load = InProcessClient::send('POST', '/control/load/' . self::SYSTEM_ID, '{"mode":"3-team-csgo"}');
        self::assertSame(200, $load->getStatusCode(), (string) $load->getBody());
        self::assertSame('load', $fake->pushed[0]->type->value);
        self::assertSame('3-team-csgo', $fake->pushed[0]->params['mode']);
        self::assertSame('0000.game', $fake->pushed[0]->params['gameFile']);

        $start = InProcessClient::send('POST', '/control/start/' . self::SYSTEM_ID);
        self::assertSame(200, $start->getStatusCode());

        $stop = InProcessClient::send('POST', '/control/stop/' . self::SYSTEM_ID);
        self::assertSame(500, $stop->getStatusCode());
        self::assertStringContainsString('busy: the console is downloading', (string) $stop->getBody());
    }

    #[Test]
    public function an_offline_agent_is_a_503_and_the_default_path_does_not_touch_the_agent(): void {
        // No hello: registered, never connected.
        $fake = new InMemoryAgentCommandQueue();
        $this->useGateways(true, $fake);

        $offline = InProcessClient::send('POST', '/control/start/' . self::SYSTEM_ID);
        self::assertSame(503, $offline->getStatusCode());
        self::assertSame([], $fake->pushed);

        // The feature off: the TCP path, which this system has no IP for (nothing is sent to the agent).
        $this->useGateways(false, $fake);
        $default = InProcessClient::send('POST', '/control/start/' . self::SYSTEM_ID);
        self::assertSame(500, $default->getStatusCode());
        self::assertStringContainsString('LaserMaxx IP is not defined', (string) $default->getBody());
        self::assertSame([], $fake->pushed);
    }

    private function useGateways(bool $feature, AgentCommandQueue $queue): void {
        $container = App::getContainer();
        $registry = App::getServiceByType(DeviceRegistry::class);
        $reader = App::getServiceByType(AgentStatusReader::class);
        self::assertInstanceOf(DeviceRegistry::class, $registry);
        self::assertInstanceOf(AgentStatusReader::class, $reader);
        $config = $this->createStub(Config::class);
        $config->method('getConfig')->willReturn($feature ? ['FEATURE_AGENTCONTROL' => 'true'] : []);
        $loadFile = new class extends GameLoadFileReader {
            public function read(System $system): ?string {
                return "SITE{1,2,EVO-5 MAXX}#\n";
            }
        };
        $factory = new ConsoleGatewayFactory(
            new FeatureConfig($config),
            $registry,
            new AgentCommandService($registry, $reader, $queue),
            $reader,
            $loadFile,
        );
        $this->restore['console.gateways'] ??= App::getService('console.gateways');
        $container->removeService('console.gateways');
        $container->addService('console.gateways', $factory);
        // There is no RoadRunner RPC in a test run: the control metrics go nowhere.
        $silent = new class extends Metrics {
            public function __construct() {
            }

            public function add(string $name, float $value, array $labels = []): void {
            }

            public function set(string $name, float $value, array $labels = []): void {
            }
        };
        foreach ($container->findByType(Metrics::class) as $name) {
            $this->restore[$name] ??= $container->getService($name);
            $container->removeService($name);
            $container->addService($name, $silent);
        }
        foreach ($container->findByType(GameControl::class) as $name) {
            $this->restore[$name] ??= $container->getService($name);
            $container->removeService($name);
        }
    }

    private function session(): string {
        $session = App::getServiceByType(AgentMessageHandler::class)?->session($this->agent->device);
        self::assertIsString($session);
        return $session;
    }

    private function hello(): ResponseInterface {
        return $this->send(['type' => 'hello', 'v' => 0, 'system' => '1', 'run' => 'run-c']);
    }

    /**
     * @param array<string, mixed> ...$messages
     */
    private function send(array ...$messages): ResponseInterface {
        return $this->post('', implode('', array_map(static fn (array $m): string => json_encode($m, JSON_THROW_ON_ERROR) . "\n", $messages)));
    }

    private function poll(string $query): ResponseInterface {
        return $this->post($query, '');
    }

    private function post(string $query, string $body): ResponseInterface {
        return InProcessClient::send(
            'POST',
            '/api/agent/v0/messages' . $query,
            $body,
            ['X-Device-Token' => $this->agent->token, 'Content-Type' => 'application/x-ndjson'],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function lines(ResponseInterface $response): array {
        return array_map(
            static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_values(array_filter(explode("\n", (string) $response->getBody()))),
        );
    }
}
