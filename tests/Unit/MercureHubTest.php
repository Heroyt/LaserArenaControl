<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Mercure\MercureHub;
use Lsr\Core\Config;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Redis;
use Tests\Support\RecordingLogger;

/**
 * An event is never allowed to fail or slow a request or an import: what the publisher does when there is no hub.
 */
final class MercureHubTest extends TestCase
{
    /** @var array<string, string> */
    private array $redisKeys = [];
    private RecordingLogger $logger;

    protected function setUp(): void {
        $this->redisKeys = [];
        $this->logger = new RecordingLogger();
    }

    #[Test]
    public function a_hub_that_hangs_delays_one_publish_only(): void {
        // Listens and never answers, like a hub that hangs.
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $hub = $this->hub([
            'MERCURE_PUBLISHER_JWT_KEY' => str_repeat('k', 32),
            'MERCURE_URL'               => 'http://' . stream_socket_get_name($server, false) . '/.well-known/mercure',
        ]);

        try {
            $start = microtime(true);
            self::assertFalse($hub->publish('lac/events', ['type' => 'game-imported']));
            self::assertLessThan(1.0, microtime(true) - $start);

            $start = microtime(true);
            for ($i = 0; $i < 20; $i++) {
                self::assertFalse($hub->publish('lac/events', ['type' => 'game-imported']));
            }
            self::assertLessThan(0.1, microtime(true) - $start);
            self::assertCount(1, $this->logger->records);
        } finally {
            fclose($server);
        }
    }

    #[Test]
    public function a_failed_live_update_does_not_silence_the_events_of_the_arena(): void {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $hub = $this->hub([
            'MERCURE_PUBLISHER_JWT_KEY' => str_repeat('k', 32),
            'MERCURE_URL'               => 'http://' . stream_socket_get_name($server, false) . '/.well-known/mercure',
        ]);

        try {
            self::assertFalse($hub->publish('lac/live/1', []));
            self::assertFalse($hub->publish('lac/events', []));
            // Both were attempted: each failure is logged, a skipped publish is not.
            self::assertCount(2, $this->logger->records);
        } finally {
            fclose($server);
        }
    }

    #[Test]
    public function nothing_is_sent_without_a_publisher_key(): void {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $hub = $this->hub(['MERCURE_URL' => 'http://' . stream_socket_get_name($server, false) . '/']);

        try {
            self::assertFalse($hub->publish('lac/events', []));
            $read = [$server];
            $write = $except = null;
            self::assertSame(0, stream_select($read, $write, $except, 0), 'The hub was called.');
        } finally {
            fclose($server);
        }
    }

    #[Test]
    public function the_browser_subscribes_to_the_topic_on_the_public_url(): void {
        self::assertSame('/.well-known/mercure?match=lac%2Fevents', $this->hub([])->subscribeUrl('lac/events'));
        self::assertSame(
            'https://arena.example/hub?match=lac%2Flive%2F2',
            $this->hub(['MERCURE_PUBLIC_URL' => 'https://arena.example/hub'])->subscribeUrl('lac/live/2'),
        );
    }

    /**
     * @param array<string, string> $env
     */
    private function hub(array $env): MercureHub {
        $config = new class ($env) extends Config {
            /**
             * @param array<string, string> $env
             */
            public function __construct(private readonly array $env) {
                parent::__construct('/tmp');
            }

            public function getConfig(?string $category = null): array {
                return $category === 'ENV' ? $this->env : ['ENV' => $this->env];
            }
        };
        $redis = $this->createStub(Redis::class);
        $redis->method('get')->willReturnCallback(fn (string $key): string | false => $this->redisKeys[$key] ?? false);
        $redis->method('set')->willReturnCallback(function (string $key, string $value): bool {
            $this->redisKeys[$key] = $value;
            return true;
        });
        $redis->method('setex')->willReturnCallback(function (string $key, int $ttl, string $value): bool {
            $this->redisKeys[$key] = $value;
            return true;
        });

        return new MercureHub($config, $redis, $this->logger);
    }
}
