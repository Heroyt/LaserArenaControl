<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\Health\SmokeProbe;
use Override;
use RuntimeException;

/**
 * A health probe that passes or fails on demand.
 */
final readonly class FakeProbe implements SmokeProbe
{
    /**
     * @param non-empty-string $name
     */
    public function __construct(private string $name, private bool $healthy = true) {
    }

    #[Override]
    public function name(): string {
        return $this->name;
    }

    #[Override]
    public function check(): void {
        if ( ! $this->healthy) {
            throw new RuntimeException($this->name . ' is down (secret-host:3306)');
        }
    }
}
