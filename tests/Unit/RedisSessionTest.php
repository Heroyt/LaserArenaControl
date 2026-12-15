<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\App;
use App\Core\RedisSession;
use Lsr\Interfaces\RequestFactoryInterface;
use Lsr\Interfaces\RequestInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Redis;

/**
 * RedisSession inside a long-running RoadRunner worker: one object serves many requests of different browsers.
 *
 * The worker loop (lsr/roadrunner HttpWorker::handleRequest) is: setRequest(), init() unless isInitialized(),
 * handle the request, close().
 */
class RedisSessionTest extends TestCase
{
    private const string STORED_ID = 'stored-session';

    /** @var array<string, string> In-memory Redis contents */
    private array $store = [];
    /** @var list<string> Keys read with GET */
    private array $reads = [];
    private Redis $redis;
    private ?object $originalRedis = null;

    protected function setUp(): void {
        // A signed-in browser with a selected laser game system.
        $stored = igbinary_serialize(['session_flash' => [], 'active_lg_system' => 2]);
        self::assertIsString($stored);
        $this->store = ['session_' . self::STORED_ID => $stored];
        $this->reads = [];
        $redis = $this->createStub(Redis::class);
        $redis->method('exists')->willReturnCallback(fn (string $key): int => isset($this->store[$key]) ? 1 : 0);
        $redis->method('get')->willReturnCallback(function (string $key): string|false {
            $this->reads[] = $key;
            return $this->store[$key] ?? false;
        });
        $redis->method('setex')->willReturnCallback(function (string $key, int $ttl, string $value): bool {
            $this->store[$key] = $value;
            return true;
        });
        $this->redis = $redis;
    }

    protected function tearDown(): void {
        if ($this->originalRedis !== null) {
            $container = App::getContainer();
            $container->removeService('redis');
            $container->addService('redis', $this->originalRedis);
            $this->originalRedis = null;
        }
    }

    public function test_first_request_of_a_fresh_worker_resumes_the_browser_session(): void {
        // The session exactly as the DI container builds it at worker boot (lazy, with its setup init()).
        $container = App::getContainer();
        if ($container->isCreated('redis')) {
            $this->originalRedis = $container->getService('redis');
        }
        $container->removeService('redis');
        $container->addService('redis', $this->redis);
        $session = $container->createService('lsr.session');
        self::assertInstanceOf(RedisSession::class, $session);

        $this->startRequest($session, ['SESSID' => self::STORED_ID]);

        self::assertSame(2, $session->get('active_lg_system'));
        self::assertStringStartsWith('SESSID=' . self::STORED_ID . ';', $session->getCookieHeader());
        $session->close();
        self::assertSame(2, $this->stored()['active_lg_system']);
    }

    public function test_data_read_before_init_does_not_replace_the_stored_session(): void {
        $session = new RedisSession($this->redis);

        // Code that reads or writes the session before the worker initialized it (no session id yet).
        $this->setRequest([]);
        self::assertNull($session->get('lang'));
        $session->set('lang', 'en');

        $this->startRequest($session, ['SESSID' => self::STORED_ID]);
        self::assertSame(2, $session->get('active_lg_system'));
        self::assertNull($session->get('lang'));
        $session->close();

        self::assertSame(['session_flash' => [], 'active_lg_system' => 2], $this->stored());
    }

    public function test_reading_without_a_session_id_never_reads_a_shared_key(): void {
        $session = new RedisSession($this->redis);
        $this->setRequest([]);

        $session->get('active_lg_system');
        $session->getFlash('fromRequest');
        $session->close();

        self::assertSame([], $this->reads);
    }

    public function test_next_browser_does_not_see_the_previous_session(): void {
        $session = new RedisSession($this->redis);

        $this->startRequest($session, ['SESSID' => self::STORED_ID]);
        $session->set('active_lg_system', 3);
        $session->close();

        $this->startRequest($session, []);
        self::assertNull($session->get('active_lg_system'));
        self::assertStringNotContainsString(self::STORED_ID, $session->getCookieHeader());
        $session->close();

        self::assertSame(3, $this->stored()['active_lg_system']);
    }

    public function test_flash_notice_as_first_access_keeps_the_stored_data(): void {
        $session = new RedisSession($this->redis);

        $this->startRequest($session, ['SESSID' => self::STORED_ID]);
        $session->flashSuccess('Saved');
        $session->close();

        $stored = $this->stored();
        self::assertSame(2, $stored['active_lg_system']);
        self::assertCount(1, $stored['session_flash_notice']);
    }

    /**
     * The worker's per-request session handling.
     *
     * @param array<string, string> $cookies
     */
    private function startRequest(RedisSession $session, array $cookies): void {
        $this->setRequest($cookies);
        if ( ! $session->isInitialized()) {
            $session->init();
        }
    }

    /**
     * @param array<string, string> $cookies
     */
    private function setRequest(array $cookies): void {
        $factory = App::getContainer()->getByType(RequestFactoryInterface::class);
        $request = $factory->fromPsrRequest(
            new Psr17Factory()->createServerRequest('GET', '/')->withCookieParams($cookies),
        );
        self::assertInstanceOf(RequestInterface::class, $request);
        App::getInstance()->setRequest($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array {
        $data = igbinary_unserialize($this->store['session_' . self::STORED_ID]);
        self::assertIsArray($data);
        return $data;
    }
}
