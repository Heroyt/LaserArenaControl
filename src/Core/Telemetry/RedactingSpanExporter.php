<?php

declare(strict_types=1);

namespace App\Core\Telemetry;

use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;

/**
 * Exception events of spans carry the exception message and a stack trace headed by it, which may hold personal data or
 * SQL values (`Span::recordException()`, used by every instrumentation): they are redacted before the export.
 */
final readonly class RedactingSpanExporter implements SpanExporterInterface
{
    public function __construct(private SpanExporterInterface $exporter) {
    }

    /**
     * @param iterable<SpanDataInterface> $batch
     *
     * @return FutureInterface<bool>
     */
    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface {
        $redacted = [];
        foreach ($batch as $span) {
            $redacted[] = $span->getEvents() === [] ? $span : new RedactedSpanData($span);
        }
        return $this->exporter->export($redacted, $cancellation);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool {
        return $this->exporter->shutdown($cancellation);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool {
        return $this->exporter->forceFlush($cancellation);
    }

}
