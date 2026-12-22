<?php

declare(strict_types=1);

namespace Tests\Support\Agent;

use App\Agent\Live\LiveSystemDirectory;

final readonly class FixedLiveSystemDirectory implements LiveSystemDirectory
{
    /**
     * @param array<int, string> $systems System id => type
     */
    public function __construct(private array $systems) {
    }

    public function ofTypes(array $types): array {
        return array_filter($this->systems, static fn (string $type): bool => in_array($type, $types, true));
    }
}
