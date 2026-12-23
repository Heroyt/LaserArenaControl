<?php

declare(strict_types=1);

namespace App\Core\Telemetry;

use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;

/**
 * Spans carry whatever an instrumentation put into them, exception messages among it. Only what
 * {@see RedactedSpanData} lists is exported.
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
            $redacted[] = new RedactedSpanData($span);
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
