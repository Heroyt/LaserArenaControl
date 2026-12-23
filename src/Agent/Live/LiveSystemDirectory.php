<?php

declare(strict_types=1);

namespace App\Agent\Live;

/**
 * Which systems a screen may show a live game of: the ones of the given types.
 */
interface LiveSystemDirectory
{
    /**
     * @param list<string> $types System types (`evo5`, `evo6`)
     * @return array<int, string> Active system ids with their type
     */
    public function ofTypes(array $types): array;

    /**
     * @return string|null The results folder of an EVO-6 system (the only one with a live feed), with a trailing slash
     */
    public function resultsDir(int $systemId): ?string;
}
