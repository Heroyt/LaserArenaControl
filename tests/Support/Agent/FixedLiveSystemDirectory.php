<?php

declare(strict_types=1);

namespace Tests\Support\Agent;

use App\Agent\Live\LiveSystemDirectory;

final readonly class FixedLiveSystemDirectory implements LiveSystemDirectory
{
    /**
     * @param array<int, string> $systems System id => type
     * @param array<int, string> $resultsDirs System id => results folder with a trailing slash
     */
    public function __construct(private array $systems, private array $resultsDirs = []) {
    }

    public function resultsDir(int $systemId): ?string {
        return $this->resultsDirs[$systemId] ?? null;
    }

    public function ofTypes(array $types): array {
        return array_filter($this->systems, static fn (string $type): bool => in_array($type, $types, true));
    }
}
