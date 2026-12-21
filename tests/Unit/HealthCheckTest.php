<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Health\DatabaseProbe;
use App\Services\Health\RedisProbe;
use App\Services\HealthCheck;
use Lsr\Caching\Cache;
use Lsr\Db\Connection;
use Lsr\Serializer\Mapper;
use Nette\Caching\Storages\MemoryStorage;
use Nette\DI\Container;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Redis;
use RedisException;
use Symfony\Component\Serializer\Serializer;
use Tests\Support\FakeProbe;

final class HealthCheckTest extends TestCase
{
    #[Test]
    public function all_probes_passing_is_healthy(): void {
        $report = new HealthCheck([new FakeProbe('database'), new FakeProbe('redis')])->run();

        self::assertTrue($report->isHealthy());
        self::assertSame(['status' => 'ok', 'checks' => ['database' => 'ok', 'redis' => 'ok']], $report->toPublicArray());
    }

    #[Test]
    public function a_failing_probe_is_named_and_does_not_hide_the_others(): void {
        $report = new HealthCheck([new FakeProbe('database', false), new FakeProbe('redis')])->run(
            new FakeProbe('page-render', false),
        );

        self::assertFalse($report->isHealthy());
        self::assertSame(
            ['status' => 'unavailable', 'checks' => ['database' => 'fail', 'redis' => 'ok', 'page-render' => 'fail']],
            $report->toPublicArray(),
        );
        // The reason is kept for operators ...
        self::assertStringContainsString('database is down', (string)$report->results[0]->error);
        // ... but is never part of the public body.
        self::assertStringNotContainsString('secret-host', json_encode($report->toPublicArray(), JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function database_probe_passes_with_a_reachable_database(): void {
        $report = new HealthCheck([new DatabaseProbe($this->connection(['pdoDriver' => 'sqlite', 'database' => ':memory:']))])->run();

        self::assertTrue($report->isHealthy(), (string)$report->results[0]->error);
    }

    #[Test]
    public function database_probe_fails_with_an_unreachable_database(): void {
        $report = new HealthCheck(
            [
                new DatabaseProbe(
                    $this->connection(['pdoDriver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'lac']),
                ),
            ],
        )->run();

        self::assertFalse($report->isHealthy());
        self::assertSame('database', $report->results[0]->name);
    }

    #[Test]
    public function redis_probe_passes_when_redis_answers(): void {
        $redis = $this->createStub(Redis::class);
        $redis->method('ping')->willReturn(true);

        $report = new HealthCheck([new RedisProbe($this->containerWith($redis))])->run();

        self::assertTrue($report->isHealthy());
    }

    #[Test]
    public function redis_probe_fails_when_the_connection_is_broken(): void {
        $redis = $this->createStub(Redis::class);
        $redis->method('ping')->willThrowException(new RedisException('read error on connection'));

        $report = new HealthCheck([new RedisProbe($this->containerWith($redis))])->run();

        self::assertFalse($report->isHealthy());
        self::assertSame('redis', $report->results[0]->name);
    }

    #[Test]
    public function redis_probe_fails_when_redis_does_not_answer_ping(): void {
        $redis = $this->createStub(Redis::class);
        $redis->method('ping')->willReturn(false);

        $report = new HealthCheck([new RedisProbe($this->containerWith($redis))])->run();

        self::assertFalse($report->isHealthy());
    }

    #[Test]
    public function redis_probe_fails_when_the_connection_cannot_even_be_created(): void {
        // Creating the "redis" service throws when Redis is down; that is a failed check, not a crash.
        $container = new Container();

        $report = new HealthCheck([new RedisProbe($container)])->run();

        self::assertFalse($report->isHealthy());
    }

    private function containerWith(Redis $redis): Container {
        $container = new Container();
        $container->addService('redis', $redis);
        return $container;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function connection(array $config): Connection {
        return new Connection(
            new Cache(new MemoryStorage()),
            new Mapper(new Serializer()),
            ['driver' => 'pdo', ...$config],
        );
    }
}
