<?php

declare(strict_types=1);

namespace App\Agent\Live;

/**
 * Where the scoring rules of a running game come from.
 */
interface LiveRulesSource
{
    /**
     * @param string $game The result file of the game (`0259.game`)
     * @return string|null Changes when the file does; null while there is no file. Cheap: no reading.
     */
    public function version(int $systemId, string $game): ?string;

    /**
     * @param string $game The result file of the game (`0259.game`)
     * @param string|null $gameTime A time of the game as the feed knows it (its start, or an event of it), to tell it from
     *                              an older game of the same file name
     * @return LiveRules|null Null when the rules cannot be read
     */
    public function rulesFor(int $systemId, string $game, ?string $gameTime): ?LiveRules;
}
