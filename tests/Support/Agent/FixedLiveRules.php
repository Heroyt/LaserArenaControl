<?php

declare(strict_types=1);

namespace Tests\Support\Agent;

use App\Agent\Live\LiveRules;
use App\Agent\Live\LiveRulesSource;

final class FixedLiveRules implements LiveRulesSource
{
    public int $reads = 0;
    public string $version = '1';
    /** The game's time given with the last read. */
    public ?string $gameTime = null;

    public function __construct(public ?LiveRules $rules) {
    }

    public function version(int $systemId, string $game): ?string {
        return $this->version;
    }

    public function rulesFor(int $systemId, string $game, ?string $gameTime): ?LiveRules {
        $this->reads++;
        $this->gameTime = $gameTime;
        return $this->rules;
    }

    /**
     * Vests 1 and 2 against 3 and 4 (teams 0 and 1), scored as the arenas play: 100, -75, -50, -50.
     */
    public static function teams(bool $solo = false, ?string $unsupported = null, ?int $minutes = null): LiveRules {
        $players = [];
        foreach ([1 => 'Alfa', 2 => 'Bravo', 3 => 'Charlie', 4 => 'Delta'] as $vest => $name) {
            $players[$vest] = ['name' => $name, 'team' => $solo ? 2 : ($vest <= 2 ? 0 : 1), 'code' => null, 'hitSeconds' => 5];
        }
        return new LiveRules($solo, 100, -75, -50, -25, $players, [0 => 'Red', 1 => 'Green'], 'TDM', 7, $unsupported, $minutes, -50, 75);
    }
}
