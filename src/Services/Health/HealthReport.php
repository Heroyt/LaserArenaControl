<?php

declare(strict_types=1);

namespace App\Services\Health;

final readonly class HealthReport
{
    /**
     * @param list<CheckResult> $results
     */
    public function __construct(public array $results) {
    }

    public function isHealthy(): bool {
        return array_all($this->results, static fn (CheckResult $result): bool => $result->ok);
    }

    /**
     * Body of the public `/health` response: only part names and their state, no error details.
     *
     * @return array{status: 'ok'|'unavailable', checks: array<string, 'ok'|'fail'>}
     */
    public function toPublicArray(): array {
        $checks = [];
        foreach ($this->results as $result) {
            $checks[$result->name] = $result->ok ? 'ok' : 'fail';
        }
        return [
            'status' => $this->isHealthy() ? 'ok' : 'unavailable',
            'checks' => $checks,
        ];
    }
}
