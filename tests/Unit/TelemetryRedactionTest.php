<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Telemetry\InstanceDetector;
use App\Core\Telemetry\LogRedactionFilter;
use App\Core\Telemetry\RedactingSpanExporter;
use App\Core\Telemetry\Telemetry;
use App\Core\Telemetry\TelemetryExtension;
use Lsr\Logging\Logger;
use Lsr\Logging\Storage\FilteredStorage;
use Lsr\Otel\DI\OtelExtension;
use Lsr\Otel\Logging\OtelStorage;
use Nette\DI\Compiler;
use Nette\DI\Container;
use Nette\DI\Extensions\DIExtension;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Common\Configuration\Configuration;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter as InMemoryLogExporter;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\Processor\SimpleLogRecordProcessor;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** What telemetry exports must not carry personal data, secrets or SQL values */
final class TelemetryRedactionTest extends TestCase
{
    private InMemoryLogExporter $logs;
    private Logger $logger;

    protected function setUp(): void {
        $this->logs = new InMemoryLogExporter();
        $provider = LoggerProvider::builder()->addLogRecordProcessor(new SimpleLogRecordProcessor($this->logs))->build();
        // As in the container: a file logger with the export beside it (config/di/extensions/otel.neon)
        $this->logger = new Logger(TMP_DIR, 'telemetry-test');
        $this->logger->addStorage(
            new FilteredStorage(new OtelStorage($provider->getLogger('test')), 'warning', new LogRedactionFilter()),
        );
    }

    /**
     * @return iterable<string, array{string, string}> Free text and the part of it that must not leave
     */
    public static function sensitive(): iterable {
        yield 'game code' => ['Game #3 (code: g9cdbec2c47cd0) is not an evo6 game.', 'g9cdbec2c47cd0'];
        yield 'game code in upper case' => ['Game G9CDBEC2C47CD0 not found', 'G9CDBEC2C47CD0'];
        yield 'name' => ['Player Žofie Nováková (1-ABCDE) not found', 'Žofie'];
        yield 'quoted name' => ['Player "Žofie Nováková" not found', 'Nováková'];
        yield 'player code' => ['Player 1-ABCDE not found', 'ABCDE'];
        yield 'path with a code' => ['Method POST is not allowed for path /results/g9cdbec2c47cd0/print/Žofie', 'g9cdbec2c47cd0'];
        yield 'IP address' => ['Request from 203.0.113.7 rejected', '203.0.113.7'];
        yield 'quoted values' => ["Duplicate entry 'jan.novak@example.com' for key 'email'", 'jan.novak'];
        yield 'a line like a frame' => ["Failed\nat Žofie Nováková, 1-ABCDE\n\tat Karel", 'Karel'];
    }

    #[DataProvider('sensitive')]
    public function test_free_text_does_not_leave_in_logs(string $text, string $part): void {
        $exception = new RuntimeException($text);

        $this->logger->error($text);
        // A listed message that carries the text after its constant start
        $this->logger->error('Failed saving game into DB. ' . $text);
        $this->logger->exception($exception);
        $this->logger->error('Agent result upload failed.', [
            'file'      => $text,
            'system'    => $text,
            'kind'      => $text,
            'status'    => $text,
            'why'       => $text,
            $text       => 1,
            'exception' => $exception,
        ]);
        $this->logger->warning('Failed to save finished game after synchronization', ['exception' => $text]);

        self::assertCount(5, $this->logs->getStorage());
        self::assertStringNotContainsString($part, $this->exportedLogs());
    }

    #[DataProvider('sensitive')]
    public function test_free_text_does_not_leave_in_spans(string $text, string $part): void {
        $exporter = new InMemoryExporter();
        $provider = new TracerProvider(new SimpleSpanProcessor(new RedactingSpanExporter($exporter)));
        $span = $provider->getTracer('test')->spanBuilder('GET /results/{code}')->startSpan();
        $span->setAttributes(['http.route' => '/results/{code}', 'url.path' => $text, 'url.query' => $text, 'db.query.text' => $text]);
        $span->addEvent('lsr.auth.operation', ['user' => $text]);
        $span->recordException(new RuntimeException($text, previous: new RuntimeException($text)));
        $span->setStatus(StatusCode::STATUS_ERROR, $text);
        $span->end();
        $provider->shutdown();

        $exported = $exporter->getSpans()[0];
        $events = [];
        foreach ($exported->getEvents() as $event) {
            $events[] = $event->getAttributes()->toArray();
        }
        $all = var_export(
            [$exported->getAttributes()->toArray(), $events, $exported->getStatus()->getDescription()],
            true,
        );
        self::assertStringNotContainsString($part, $all);
        // What stays is still of use
        self::assertSame(['http.route' => '/results/{code}'], $exported->getAttributes()->toArray());
        self::assertSame(StatusCode::STATUS_ERROR, $exported->getStatus()->getCode());
        self::assertSame(RuntimeException::class, $events[1]['exception.type']);
        self::assertStringContainsString("\tat ", $events[1]['exception.stacktrace']);
        self::assertStringContainsString('Caused by: RuntimeException', $events[1]['exception.stacktrace']);
    }

    public function test_the_stack_trace_of_a_span_names_only_code_that_php_has_loaded(): void {
        $message = implode("\n", [
            'Import failed',
            "\tat {closure jan.novak@example.com}(Unknown Source)",
            "\tat {closure 1-ABCDE}(RedactedSpanData.php:1)",
            "\tat jan.novak(Unknown Source)",
            "\tat g9cdbec2c47cd0(RedactedSpanData.php:1)",
            "\tat App.Core.Telemetry.RedactedSpanData.Karel(RedactedSpanData.php:1)",
            "\tat App.Core.Telemetry.RedactedSpanData.getName(1-ABCDE.php:1)",
            "\tat {closure}(jan.novak@example.com.php:1)",
        ]);
        $exporter = new InMemoryExporter();
        $provider = new TracerProvider(new SimpleSpanProcessor(new RedactingSpanExporter($exporter)));
        $span = $provider->getTracer('test')->spanBuilder('operation')->startSpan();
        // Thrown in a closure, so the trace has a frame of one
        $throw = static function () use ($message): never {
            throw new RuntimeException($message, previous: new RuntimeException($message));
        };
        try {
            $throw();
        } catch (RuntimeException $e) {
            $span->recordException($e);
        }
        $span->end();
        $provider->shutdown();

        $trace = $exporter->getSpans()[0]->getEvents()[0]->getAttributes()->toArray()['exception.stacktrace'];
        foreach (['jan.novak', '1-ABCDE', 'g9cdbec2c47cd0', 'Karel'] as $part) {
            self::assertStringNotContainsString($part, $trace);
        }
        self::assertStringContainsString("\tat Tests.Unit.TelemetryRedactionTest.{closure}(TelemetryRedactionTest.php:", $trace);
        self::assertStringContainsString("\tat Tests.Unit.TelemetryRedactionTest." . __FUNCTION__ . '(TelemetryRedactionTest.php:', $trace);
        self::assertStringContainsString('Caused by: RuntimeException', $trace);
    }

    public function test_an_exported_log_record_keeps_the_template_the_listed_context_and_the_place(): void {
        $line = __LINE__ + 1;
        $this->logger->error('Failed to synchronize "evo5" system (game 12)', [
            'system'    => 'evo5',
            'attempt'   => 2,
            'exception' => new RuntimeException('Karel', 7),
        ]);

        $record = $this->logs->getStorage()[0];
        self::assertSame('Failed to synchronize', $record->getBody());
        $attributes = $record->getAttributes()->toArray();
        self::assertSame('evo5', $attributes['system']);
        self::assertSame(2, $attributes['attempt']);
        self::assertSame('telemetry-test', $attributes['lsr.logger.name']);
        self::assertSame('tests/Unit/TelemetryRedactionTest.php', $attributes['code.file.path']);
        self::assertSame($line, $attributes['code.line.number']);
        self::assertSame(RuntimeException::class, $attributes['exception.type']);
        self::assertStringStartsWith('at tests/Unit/TelemetryRedactionTest.php:', $attributes['exception.stacktrace']);
    }

    public function test_an_unlisted_message_is_exported_as_its_place_only(): void {
        $this->logger->warning('Player Žofie');

        self::assertSame(LogRedactionFilter::NOT_EXPORTED, $this->logs->getStorage()[0]->getBody());
    }

    public function test_processes_at_once_have_ids_of_their_own_and_a_freed_one_is_used_again(): void {
        $directory = sys_get_temp_dir() . '/lac-instance-' . bin2hex(random_bytes(6)) . '/';
        $first = new InstanceDetector($directory, 'http');
        $second = new InstanceDetector($directory, 'http');
        $ids = [$first->id(), $second->id()];

        unset($first);
        $third = new InstanceDetector($directory, 'http');

        self::assertSame([php_uname('n') . ':http-0', php_uname('n') . ':http-1'], $ids);
        self::assertSame($ids[0], $third->id());
        unset($second, $third);
        array_map(unlink(...), glob($directory . '*') ?: []);
        rmdir($directory);
    }

    public function test_a_container_with_the_export_on_registers_everything_before_the_first_provider(): void {
        $names = [
            'OTEL_EXPORTER_OTLP_TIMEOUT',
            'OTEL_PHP_DETECTORS',
            'OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE',
            'OTEL_SERVICE_NAME',
            'OTEL_BSP_SCHEDULE_DELAY',
            'OTEL_BSP_MAX_EXPORT_BATCH_SIZE',
            'OTEL_BLRP_SCHEDULE_DELAY',
        ];
        $before = [];
        foreach ($names as $name) {
            $before[$name] = [getenv($name), $_SERVER[$name] ?? null, $_ENV[$name] ?? null];
            putenv($name . '=');
            $_SERVER[$name] = $_ENV[$name] = '';
        }

        // A class of its own for every run: the container is compiled and evaluated here
        $class = 'TelemetryTestContainer' . bin2hex(random_bytes(6));
        $compiler = new Compiler();
        $compiler->addExtension('otel', new OtelExtension());
        $compiler->addExtension('telemetry', new TelemetryExtension());
        // Lazy services as in the application, so nothing may depend on a service being initialized
        $compiler->addExtension('di', new DIExtension());
        $compiler->addConfig(['di' => ['lazy' => true], 'parameters' => ['telemetry' => ['enabled' => true]]]);
        eval($compiler->setClassName($class)->compile());

        try {
            $container = new $class();
            assert($container instanceof Container);
            $resource = $container->getByType(ResourceInfo::class)->getAttributes();

            self::assertStringContainsString(':cli-', (string) $resource->get('service.instance.id'));
            self::assertSame('laser-arena-control', $resource->get('service.name'));
            self::assertSame(250, Configuration::getInt('OTEL_EXPORTER_OTLP_TIMEOUT'));
            self::assertSame(['host', 'lac_instance'], Configuration::getList('OTEL_PHP_DETECTORS'));
            self::assertSame('delta', Configuration::getEnum('OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE'));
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

    private function exportedLogs(): string {
        $exported = [];
        foreach ($this->logs->getStorage() as $record) {
            $exported[] = [$record->getBody(), $record->getAttributes()->toArray()];
        }
        return var_export($exported, true);
    }
}
