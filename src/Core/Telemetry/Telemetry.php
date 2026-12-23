<?php

declare(strict_types=1);

namespace App\Core\Telemetry;

use Lsr\Core\App;
use Lsr\Logging\Interface\StorageInterface;
use Lsr\Logging\Logger;
use OpenTelemetry\SDK\Registry;

/**
 * OpenTelemetry export (`lsr/otel`, config/di/extensions/otel.neon): off unless OTEL_EXPORTER_OTLP_ENDPOINT is set.
 * Everything else is configured by the standard OTEL_* variables; {@see self::DEFAULTS} only fills the ones not set.
 */
final class Telemetry
{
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
     * Before the DI container creates the providers: the defaults, the span exporter that removes personal data and the
     * transport that stops sending to a collector that does not answer. Does nothing when the export is off.
     */
    public static function bootstrap(): void {
        $enabled = self::isEnabled(static function (string $name): ?string {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
            return is_string($value) ? $value : null;
        });
        if ( ! $enabled) {
            return;
        }

        foreach (self::DEFAULTS as $name => $value) {
            // An empty variable is an unset one, as for the SDK: it would fall back to its own default (a 10 s timeout)
            if ((string) getenv($name) === '' && ($_SERVER[$name] ?? '') === '' && ($_ENV[$name] ?? '') === '') {
                putenv($name . '=' . $value);
                $_SERVER[$name] = $_ENV[$name] = $value;
            }
        }
        Registry::registerSpanExporterFactory('otlp', RedactingOtlpSpanExporterFactory::class, true);
        Registry::registerTransportFactory('http', BackoffTransportFactory::class, true);
    }

    /**
     * A file logger (`<path>/<name>-<date>.log`) for code that creates its own. The export attaches itself to the
     * loggers of the DI container only, so these have to be created here to be exported as well.
     */
    public static function logger(string $path, string $name): Logger {
        $logger = new Logger($path, $name);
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
