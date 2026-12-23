<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Telemetry\BackoffTransport;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\ErrorFuture;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/** A collector that does not answer is asked less and less often, and not at all in between */
final class BackoffTransportTest extends TestCase
{
    private int $now = 1000;

    /** @var list<string> The addresses that were really sent to */
    private array $sent = [];

    /** @var array<string,Throwable> Failures by address */
    private array $failures = [];

    public function test_pause_doubles_after_every_failure_and_ends_with_a_success(): void {
        $traces = $this->transport('http://a.test:4318/v1/traces');
        $this->failures['http://a.test:4318/v1/traces'] = self::unreachable();

        self::assertFalse($this->send($traces), 'The failed send is reported');
        // Attempts happen only when the pause is over: 5 s, then 10 s, then 20 s
        foreach ([5, 10, 20] as $pause) {
            $this->now += $pause - 1;
            self::assertTrue($this->send($traces), 'A batch dropped in the pause is not an error of its own');
            $attempts = count($this->sent);
            $this->now++;
            $this->send($traces);
            self::assertCount($attempts + 1, $this->sent);
        }

        $this->failures = [];
        $this->now += 40;
        $this->send($traces);
        $this->send($traces);
        self::assertCount(6, $this->sent, 'No pause after a success');

        $this->failures['http://a.test:4318/v1/traces'] = self::unreachable();
        $this->send($traces);
        $this->now += 5;
        $this->send($traces);
        self::assertCount(8, $this->sent, 'The pauses start over from the shortest');
    }

    public function test_an_unreachable_collector_is_not_asked_for_the_other_signals(): void {
        $this->failures['http://b.test:4318/v1/traces'] = self::unreachable();

        $this->send($this->transport('http://b.test:4318/v1/traces'));
        $this->send($this->transport('http://b.test:4318/v1/metrics'));

        self::assertSame(['http://b.test:4318/v1/traces'], $this->sent);
    }

    public function test_a_refused_signal_does_not_pause_the_others(): void {
        $this->failures['http://c.test:4318/v1/metrics'] = new RuntimeException('Not Found', 404);
        $metrics = $this->transport('http://c.test:4318/v1/metrics');

        $this->send($metrics);
        $this->send($metrics);
        $this->send($this->transport('http://c.test:4318/v1/traces'));

        self::assertSame(['http://c.test:4318/v1/metrics', 'http://c.test:4318/v1/traces'], $this->sent);
    }

    public function test_the_next_process_keeps_the_pause(): void {
        $directory = sys_get_temp_dir() . '/lac-backoff-' . uniqid() . '/';
        mkdir($directory);
        $endpoint = 'http://d.test:4318/v1/traces';
        $this->failures[$endpoint] = self::unreachable();
        try {
            $this->send($this->transport($endpoint, $directory));
            // What a new process knows: nothing but the files
            new ReflectionProperty(BackoffTransport::class, 'failed')->setValue(null, []);

            $this->send($this->transport($endpoint, $directory));
            self::assertCount(1, $this->sent);

            $this->now += 5;
            $this->failures = [];
            $this->send($this->transport($endpoint, $directory));
            self::assertCount(2, $this->sent);
            self::assertSame([], glob($directory . '*'), 'A success ends the pause for every process');
        } finally {
            array_map(unlink(...), (array) glob($directory . '*'));
            rmdir($directory);
        }
    }

    public function test_the_default_port_and_the_case_of_the_address_name_the_same_collector(): void {
        $this->failures['http://e.test/v1/traces'] = self::unreachable();

        $this->send($this->transport('http://e.test/v1/traces'));
        $this->send($this->transport('HTTP://E.test:80/v1/metrics'));

        self::assertSame(['http://e.test/v1/traces'], $this->sent);
    }

    public function test_another_scheme_is_another_collector(): void {
        $this->failures['http://f.test/v1/traces'] = self::unreachable();

        $this->send($this->transport('http://f.test/v1/traces'));
        $this->send($this->transport('https://f.test/v1/metrics'));

        self::assertSame(['http://f.test/v1/traces', 'https://f.test/v1/metrics'], $this->sent);
    }

    private static function unreachable(): Throwable {
        // What PsrTransport returns when the client could not connect
        return new RuntimeException(
            'Export retry limit exceeded',
            0,
            new ConnectException('Connection refused', new Request('POST', 'http://collector.test')),
        );
    }

    private function send(BackoffTransport $transport): bool {
        try {
            $transport->send('payload')->await();
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function transport(string $endpoint, ?string $directory = null): BackoffTransport {
        $inner = $this->createStub(TransportInterface::class);
        $inner->method('send')->willReturnCallback(function () use ($endpoint) {
            $this->sent[] = $endpoint;
            return isset($this->failures[$endpoint])
                ? new ErrorFuture($this->failures[$endpoint])
                : new CompletedFuture(null);
        });
        return new BackoffTransport($inner, $endpoint, fn (): int => $this->now, $directory);
    }

}
