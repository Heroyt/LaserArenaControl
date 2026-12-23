<?php

declare(strict_types=1);

namespace App\Core\Telemetry;

use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\SDK\Common\Export\TransportFactoryInterface;
use OpenTelemetry\SDK\Common\Export\TransportInterface;

/** The `http` transport of the SDK without retries and behind {@see BackoffTransport} (registered by {@see Telemetry}) */
final class BackoffTransportFactory implements TransportFactoryInterface
{
    /**
     * @param  array<string,string|string[]>  $headers
     * @param  string|string[]|null  $compression
     *
     * @return TransportInterface<string>
     */
    public function create(
        string  $endpoint,
        string  $contentType,
        array   $headers = [],
        $compression = null,
        float   $timeout = 10.,
        int     $retryDelay = 100,
        int     $maxRetries = 3,
        ?string $cacert = null,
        ?string $cert = null,
        ?string $key = null,
    ): TransportInterface {
        // No retries: each one is a sleep and another timeout in a process that serves the arena
        $transport = (new OtlpHttpTransportFactory())->create(
            $endpoint,
            $contentType,
            $headers,
            $compression,
            $timeout,
            $retryDelay,
            0,
            $cacert,
            $cert,
            $key,
        );
        /** @var TransportInterface<string> $transport */
        return new BackoffTransport($transport, $endpoint, directory: TMP_DIR);
    }
}
