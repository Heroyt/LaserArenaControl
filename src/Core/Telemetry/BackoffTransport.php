<?php

declare(strict_types=1);

namespace App\Core\Telemetry;

use Closure;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\ErrorFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Throwable;

/**
 * Keeps a collector that does not answer out of the way.
 *
 * The export is synchronous: a worker sends after a response, a task or a job and takes the next one only when the send
 * returns. So a failed send is not retried, and for a pause that doubles with every further failure nothing is sent at
 * all; what would have been sent in the pause is dropped. The first send that succeeds ends the pauses.
 *
 * A collector that cannot be reached pauses every signal; one that answers with an error only the signal it refused.
 *
 * The pauses are kept in files as well, shared by all processes: RoadRunner replaces an HTTP worker after a few
 * requests, and each new one would try the dead collector again.
 *
 * @implements TransportInterface<string>
 */
final class BackoffTransport implements TransportInterface
{
    private const int FIRST_PAUSE = 5;
    private const int LONGEST_PAUSE = 300;

    /** @var array<string,array{failures:int,until:int}> By collector or signal address; all exporters of the process */
    private static array $failed = [];

    private readonly string $collector;

    /** @var Closure():int */
    private readonly Closure $now;

    /**
     * @param  TransportInterface<string>  $transport  Without retries of its own
     * @param  (Closure():int)|null  $now  Seconds of a monotonic clock, the same for all processes
     * @param  string|null  $directory  Where the pauses are shared with other processes (with a trailing slash)
     */
    public function __construct(
        private readonly TransportInterface $transport,
        private readonly string             $endpoint,
        ?Closure                            $now = null,
        private readonly ?string            $directory = null,
    ) {
        // Scheme, host and the effective port, however the address is written
        $url = parse_url($endpoint) ?: [];
        $scheme = strtolower($url['scheme'] ?? '');
        $this->collector = $scheme . ' ' . strtolower($url['host'] ?? '') . ' ' . ($url['port'] ?? ($scheme === 'http' ? 80 : 443));
        $this->now = $now ?? static fn (): int => intdiv(hrtime(true), 1_000_000_000);
    }

    public function contentType(): string {
        return $this->transport->contentType();
    }

    /**
     * @return FutureInterface<string|null>
     */
    public function send(string $payload, ?CancellationInterface $cancellation = null): FutureInterface {
        $now = ($this->now)();
        $collector = $this->failure($this->collector, $now);
        $endpoint = $this->failure($this->endpoint, $now);
        if ($now < max($collector['until'] ?? 0, $endpoint['until'] ?? 0)) {
            // Success without a payload: a failure would be logged by the SDK for every dropped batch
            return new CompletedFuture(null);
        }

        try {
            $response = $this->transport->send($payload, $cancellation)->await();
        } catch (Throwable $e) {
            $key = $e->getPrevious() instanceof NetworkExceptionInterface ? $this->collector : $this->endpoint;
            $failures = (($key === $this->collector ? $collector : $endpoint)['failures'] ?? 0) + 1;
            // Counted from after the attempt, which took a timeout of its own
            $until = ($this->now)() + min(self::FIRST_PAUSE << min($failures - 1, 10), self::LONGEST_PAUSE);
            self::$failed[$key] = ['failures' => $failures, 'until' => $until];
            if ($this->directory !== null) {
                // Without the file the pause is this process's only
                @file_put_contents($this->file($key), $failures . ' ' . $until, LOCK_EX);
            }
            return new ErrorFuture($e);
        }

        foreach ([[$this->collector, $collector], [$this->endpoint, $endpoint]] as [$key, $failure]) {
            if ($failure !== null) {
                unset(self::$failed[$key]);
                if ($this->directory !== null) {
                    @unlink($this->file($key));
                }
            }
        }
        return new CompletedFuture($response);
    }

    /**
     * The last failure of an address, seen by this process or another one.
     *
     * @return array{failures:int,until:int}|null
     */
    private function failure(string $key, int $now): ?array {
        $known = self::$failed[$key] ?? null;
        if ($this->directory === null || ($known !== null && $now < $known['until'])) {
            return $known;
        }
        $shared = @file_get_contents($this->file($key));
        if ($shared === false) {
            return $known;
        }
        [$failures, $until] = array_map(intval(...), explode(' ', $shared . ' '));
        // A pause longer than any is one of a clock before a restart of the machine
        return $until - $now > self::LONGEST_PAUSE ? null : ['failures' => $failures, 'until' => $until];
    }

    private function file(string $key): string {
        return $this->directory . 'otel-backoff-' . md5($key);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool {
        return $this->transport->shutdown($cancellation);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool {
        return $this->transport->forceFlush($cancellation);
    }
}
