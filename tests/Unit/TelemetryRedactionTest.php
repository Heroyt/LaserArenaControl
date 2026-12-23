<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Telemetry\LogRedactionFilter;
use App\Core\Telemetry\RedactingSpanExporter;
use App\Core\Telemetry\Redactor;
use App\Core\Telemetry\Telemetry;
use Lsr\Logging\LogRecord;
use OpenTelemetry\SDK\Common\Configuration\Configuration;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use RuntimeException;

/** What telemetry exports must not carry personal data, secrets or SQL values */
final class TelemetryRedactionTest extends TestCase
{
    private const string MESSAGE = "Duplicate entry 'jan.novak@example.com' for key 'email'";

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function texts(): iterable {
        yield 'database error' => [self::MESSAGE, ['jan.novak', 'example.com']];
        yield 'statement' => ["Query failed: SELECT * FROM users WHERE id = 1234 AND nick = Karel", ['1234', 'Karel']];
        yield 'mail address' => ['Sending to karel+liga@example.cz failed', ['karel', 'example.cz']];
        yield 'link with a secret' => ['GET https://laserliga.cz/registration?hash=abcdef failed', ['abcdef']];
        yield 'session id' => ['Session 50902fd477eb8d922213b58a48ad95fe515b0a3ab9ed expired', ['50902fd477eb']];
        yield 'bearer token' => ['Authorization: Bearer s3cr3t-token', ['s3cr3t']];
        yield 'address' => ['Request from 203.0.113.7 rejected', ['203.0.113.7']];
        yield 'relative address with a secret' => ['GET /user/reset?token=abc123&email=karel failed', ['abc123', 'karel']];
        yield 'address without a scheme' => ['GET laserliga.cz/login?hash=abc123 failed', ['abc123']];
        yield 'IPv6' => ['Client 2a02:8308:900b:1234::1 rejected', ['2a02', '900b']];
        yield 'shortened IPv6' => ['Client fe80::1f2e rejected', ['fe80', '1f2e']];
        yield 'player code' => ['Player 1-AB12C not found', ['AB12C']];
        yield 'credentials of an address' => ['Cannot open rtsp://admin:hunter2@camera/stream', ['admin', 'hunter2']];
    }

    public function test_times_and_static_calls_stay(): void {
        $text = 'Job Ad::add() failed at 12:34:56';

        self::assertSame($text, Redactor::text($text));
    }

    public function test_an_empty_variable_gets_the_default_of_the_application(): void {
        $values = [
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://127.0.0.1:9',
            'OTEL_EXPORTER_OTLP_TIMEOUT'  => '',
            'OTEL_PHP_DETECTORS'          => '',
        ];
        $names = [...array_keys($values), 'OTEL_SERVICE_NAME', 'OTEL_BSP_SCHEDULE_DELAY', 'OTEL_BSP_MAX_EXPORT_BATCH_SIZE', 'OTEL_BLRP_SCHEDULE_DELAY'];
        $before = [];
        foreach ($names as $name) {
            $before[$name] = [getenv($name), $_SERVER[$name] ?? null, $_ENV[$name] ?? null];
        }
        foreach ($values as $name => $value) {
            putenv($name . '=' . $value);
            $_SERVER[$name] = $_ENV[$name] = $value;
        }

        try {
            Telemetry::bootstrap();

            self::assertSame(250, Configuration::getInt('OTEL_EXPORTER_OTLP_TIMEOUT'));
            self::assertSame(['host'], Configuration::getList('OTEL_PHP_DETECTORS'));
        } finally {
            foreach ($before as $name => [$process, $server, $env]) {
                putenv($process === false ? $name : $name . '=' . $process);
                unset($_SERVER[$name], $_ENV[$name]);
                if ($server !== null) {
                    $_SERVER[$name] = $server;
                }
                if ($env !== null) {
                    $_ENV[$name] = $env;
                }
            }
        }
    }

    /**
     * @param list<string> $removed
     */
    #[DataProvider('texts')]
    public function test_sensitive_parts_are_removed(string $text, array $removed): void {
        $redacted = Redactor::text($text);

        foreach ($removed as $part) {
            self::assertStringNotContainsString($part, $redacted);
        }
    }

    public function test_the_exported_log_record_keeps_only_the_exception_of_the_context(): void {
        $record = (new LogRedactionFilter())(new LogRecord(
            LogLevel::ERROR,
            self::MESSAGE,
            ['user' => ['name' => 'Jan Novák'], 'exception' => new RuntimeException(self::MESSAGE)],
            'app',
        ));

        self::assertNotNull($record);
        self::assertSame('app', $record->loggerName);
        $exported = $record->message . json_encode($record->context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('RuntimeException', $exported);
        self::assertStringContainsString('Duplicate entry', $exported);
        self::assertStringNotContainsString('jan.novak', $exported);
        self::assertStringNotContainsString('Jan Novák', $exported);
    }

    public function test_exception_events_of_spans_are_redacted(): void {
        $exporter = new InMemoryExporter();
        $provider = new TracerProvider(new SimpleSpanProcessor(new RedactingSpanExporter($exporter)));
        $span = $provider->getTracer('test')->spanBuilder('operation')->startSpan();
        $span->recordException(new RuntimeException(self::MESSAGE, previous: new RuntimeException('Karel "Kaja" K.')));
        $span->end();
        $provider->shutdown();

        $attributes = $exporter->getSpans()[0]->getEvents()[0]->getAttributes()->toArray();
        $exported = $attributes['exception.message'] . $attributes['exception.stacktrace'];
        self::assertSame(RuntimeException::class, $attributes['exception.type']);
        self::assertStringContainsString("Duplicate entry '?'", $attributes['exception.message']);
        self::assertStringContainsString('at ', $attributes['exception.stacktrace']);
        self::assertStringContainsString('Caused by: RuntimeException', $attributes['exception.stacktrace']);
        self::assertStringNotContainsString('jan.novak', $exported);
        self::assertStringNotContainsString('Kaja', $exported);
    }

    public function test_telemetry_is_off_without_an_endpoint(): void {
        self::assertFalse(Telemetry::isEnabled(static fn (string $name): ?string => null));
        self::assertFalse(Telemetry::isEnabled(static fn (string $name): ?string => ''));
        self::assertTrue(Telemetry::isEnabled(
            static fn (string $name): ?string => $name === 'OTEL_EXPORTER_OTLP_ENDPOINT' ? 'http://collector:4318' : null,
        ));
        self::assertFalse(Telemetry::isEnabled(static fn (string $name): ?string => match ($name) {
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector:4318',
            'OTEL_SDK_DISABLED'           => 'true',
            default                       => null,
        }));
    }

}
