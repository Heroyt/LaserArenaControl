<?php

declare(strict_types=1);

namespace App\Core\Telemetry;

use OpenTelemetry\Contrib\Otlp\SpanExporterFactory;
use OpenTelemetry\SDK\Trace\SpanExporter\SpanExporterFactoryInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;

/** The `otlp` span exporter of the SDK behind {@see RedactingSpanExporter} (registered by {@see Telemetry}) */
final class RedactingOtlpSpanExporterFactory implements SpanExporterFactoryInterface
{
    public function create(): SpanExporterInterface {
        return new RedactingSpanExporter(new SpanExporterFactory()->create());
    }

}
