<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Cron\ArenaMetricsJob;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use App\Services\ResultFileImportStateRepository;
use DateTimeImmutable;
use Lsr\Core\App;
use Lsr\Db\DB;
use Lsr\Otel\InstrumentationRegistry;
use Lsr\Scheduler\SchedulerJobContext;
use OpenTelemetry\SDK\Logs\NoopLoggerProvider;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Spiral\RoadRunner\Metrics\Metrics;

/**
 * The gauges of the arena's state. Needs the database installed (`bin/console install`) and Redis; run with
 * `composer test:integration`. Everything runs in a rolled-back transaction.
 */
final class ArenaMetricsJobTest extends TestCase
{
    private InMemoryExporter $exported;
    private MeterProvider $meters;

    protected function setUp(): void {
        DB::getConnection()->begin();
        foreach (['devices', 'result_file_imports', 'liga_outbox'] as $table) {
            DB::delete($table, ['1 = 1']);
        }
        $this->exported = new InMemoryExporter();
        $this->meters = MeterProvider::builder()->addReader(new ExportingReader($this->exported))->build();
    }

    protected function tearDown(): void {
        DB::getConnection()->rollback();
    }

    #[Test]
    public function reports_offline_agents_unfinished_imports_and_the_certificate(): void {
        App::getServiceByType(DeviceRegistry::class)?->register(DeviceType::AGENT, 'Test agent', 1);
        $now = date('Y-m-d H:i:s');
        foreach (['queued', 'failed', 'failed', 'imported'] as $index => $status) {
            $this->importState($index, $status, $now);
        }
        // Given up long ago: not part of a backlog
        $this->importState(9, 'failed', '2026-01-01 10:00:00');
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $request = openssl_csr_new(['commonName' => 'arena.test'], $key);
        openssl_x509_export(openssl_csr_sign($request, null, $key, 30), $pem);
        $file = (string) tempnam(sys_get_temp_dir(), 'cert');
        file_put_contents($file, $pem);

        try {
            $this->job($file)->run($this->context());
        } finally {
            unlink($file);
        }

        $values = $this->values();
        self::assertSame(
            ['lac.agent.offline' => 1, 'lac.agent.registered' => 1],
            ['lac.agent.offline' => $values['lac.agent.offline'], 'lac.agent.registered' => $values['lac.agent.registered']],
        );
        self::assertSame(
            [1, 0, 2],
            [
                $values['lac.import.pending queued'],
                $values['lac.import.pending processing'],
                $values['lac.import.pending failed'],
            ],
        );
        self::assertEqualsWithDelta(30 * 86400, $values['lac.certificate.expires_in'], 120);
        // The outbox is off
        self::assertArrayNotHasKey('lac.outbox.pending', $values);
    }

    #[Test]
    public function reports_nothing_while_telemetry_is_off(): void {
        $this->job('', enabled: false)->run($this->context());

        self::assertSame([], $this->values());
    }

    private function importState(int $index, string $status, string $updated): void {
        DB::insert(ResultFileImportStateRepository::TABLE, [
            'path'       => '/results/' . $index . '.game',
            'path_hash'  => sha1((string) $index),
            'system'     => 'evo5',
            'status'     => $status,
            'created_at' => $updated,
            'updated_at' => $updated,
        ]);
    }

    private function job(string $certificate, bool $enabled = true): ArenaMetricsJob {
        $container = App::getContainer();

        return $container->createInstance(ArenaMetricsJob::class, [
            'instrumentation' => new InstrumentationRegistry(new TracerProvider(), $this->meters, new NoopLoggerProvider()),
            'metrics'         => $this->createStub(Metrics::class),
            'enabled'         => $enabled,
            'certificate'     => $certificate,
        ]);
    }

    private function context(): SchedulerJobContext {
        return new SchedulerJobContext('arenaMetrics', new DateTimeImmutable(), null);
    }

    /** @return array<string, int|float> The last value of each gauge, with its state where it has one */
    private function values(): array {
        $this->meters->forceFlush();
        $values = [];
        foreach ($this->exported->collect() as $metric) {
            foreach ($metric->data->dataPoints as $point) {
                $state = $point->attributes->get('lac.import.state');
                $values[$metric->name . ($state === null ? '' : ' ' . $state)] = $point->value;
            }
        }

        return $values;
    }
}
