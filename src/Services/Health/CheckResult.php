<?php

declare(strict_types=1);

namespace App\Services\Health;

final readonly class CheckResult
{
    /**
     * @param non-empty-string $name
     * @param string|null $error Failure reason, meant for operators only (CLI, logs), never for HTTP responses.
     */
    public function __construct(
        public string  $name,
        public bool    $ok,
        public float   $durationMs,
        public ?string $error = null,
    ) {
    }
}
