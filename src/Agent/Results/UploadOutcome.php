<?php

declare(strict_types=1);

namespace App\Agent\Results;

/**
 * The answer of the upload endpoint: an HTTP status the agent acts on (docs/protocol.md of lac-agent) and a body.
 */
final readonly class UploadOutcome
{
    /**
     * @param array<string, mixed> $body
     */
    public function __construct(
        public int   $status,
        public array $body,
    ) {
    }
}
