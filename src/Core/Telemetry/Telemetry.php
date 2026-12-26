<?php

declare(strict_types=1);

namespace App\Core\Telemetry;

use App\Core\Logging\MaskedLogger;
use Lsr\Core\App;
use Lsr\Logging\Interface\StorageInterface;
use Lsr\Logging\Logger;
use OpenTelemetry\SDK\Registry;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;

/**
 * OpenTelemetry export (`lsr/otel`, config/di/extensions/otel.neon): off unless OTEL_EXPORTER_OTLP_ENDPOINT is set.
 * Everything else is configured by the standard OTEL_* variables; {@see self::DEFAULTS} only fills the ones not set.
 */
final class Telemetry
{
    /** The slot of this process, the same for every provider and container */
    private static ?InstanceDetector $instance = null;

    /**
     * A collector that is down must not slow the arena: the export gives up after a quarter of a second and pauses
     * after a failure ({@see BackoffTransport}), and the batches are sent at the flush boundaries after a response, a
     * task or a scheduled job (RoadRunner), not while code runs.
     */
    private const array DEFAULTS = [
        'OTEL_SERVICE_NAME'              => 'laser-arena-control',
        'OTEL_EXPORTER_OTLP_TIMEOUT'     => '250',
        'OTEL_BSP_SCHEDULE_DELAY'        => '60000',
        'OTEL_BSP_MAX_EXPORT_BATCH_SIZE' => '2048',
        'OTEL_BLRP_SCHEDULE_DELAY'       => '60000',
        // Resource detectors besides env, sdk and service; not `process`: it exports the command line with its arguments
        'OTEL_PHP_DETECTORS'             => 'host',
        // Processes come and go (RoadRunner workers): each export carries what happened since the last one
        'OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE' => 'delta',
    ];

    /**
     * @param callable(string): ?string $env Value of an environment variable, null when not set
     */
    public static function isEnabled(callable $env): bool {
        $endpoint = $env('OTEL_EXPORTER_OTLP_ENDPOINT');
        return $endpoint !== null && trim($endpoint) !== ''
            && ! filter_var($env('OTEL_SDK_DISABLED') ?? 'false', FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The resource of the providers, with everything registered that has to be there before they are created. A DI
     * container compiled with the export on builds it this way ({@see TelemetryExtension}), so the one switch
     * `telemetry.enabled` decides both.
     */
    public static function resource(): ResourceInfo {
        self::register();
        return ResourceInfoFactory::defaultResource();
    }

    /**
     * The defaults, the instance id, the span exporter that removes personal data and the transport that stops sending
     * to a collector that does not answer.
     */
    public static function register(): void {
        foreach (self::DEFAULTS as $name => $value) {
            if (self::env($name) === '') {
                self::setEnv($name, $value);
            }
        }
        $detectors = self::env('OTEL_PHP_DETECTORS');
        if ( ! str_contains($detectors, InstanceDetector::NAME)) {
            self::setEnv('OTEL_PHP_DETECTORS', $detectors . ',' . InstanceDetector::NAME);
        }

        $mode = self::env('RR_MODE');
        Registry::registerResourceDetector(
            InstanceDetector::NAME,
            self::$instance ??= new InstanceDetector(TMP_DIR . 'otel/', $mode === '' ? 'cli' : $mode),
        );
        Registry::registerSpanExporterFactory('otlp', RedactingOtlpSpanExporterFactory::class, true);
        Registry::registerTransportFactory('http', BackoffTransportFactory::class, true);
    }

    /** An empty variable is an unset one, as for the SDK: it would fall back to its own default (a 10 s timeout) */
    private static function env(string $name): string {
        foreach ([$_SERVER[$name] ?? null, getenv($name), $_ENV[$name] ?? null] as $value) {
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }
        return '';
    }

    private static function setEnv(string $name, string $value): void {
        putenv($name . '=' . $value);
        $_SERVER[$name] = $_ENV[$name] = $value;
    }

    /**
     * A file logger (`<path>/<name>-<date>.log`) for code that creates its own. The export attaches itself to the
     * loggers of the DI container only, so these have to be created here to be exported as well.
     */
    public static function logger(string $path, string $name): Logger {
        $logger = new MaskedLogger($path, $name);
        $container = App::getContainer();
        /** @var array{telemetry?: array{enabled: bool}} $parameters */
        $parameters = $container->getParameters();
        if ($parameters['telemetry']['enabled'] ?? false) {
            $export = $container->getService('telemetry.logStorage');
            assert($export instanceof StorageInterface);
            $logger->addStorage($export);
        }
        return $logger;
    }
}
