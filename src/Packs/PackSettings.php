<?php

declare(strict_types=1);

namespace App\Packs;

use App\Core\Info;

/**
 * The warning levels, set on the pack overview. The "empty" level follows the console's own `battery_warning_level`
 * (as the agent reports it) until the arena sets one.
 */
readonly class PackSettings
{
    private const string LEVELS = 'packs-levels';
    private const string CONSOLE = 'packs-console-level-';

    public function thresholds(int $systemId): PackThresholds {
        /** @var array{charge?: int, empty?: int|null} $levels */
        $levels = (array) Info::get(self::LEVELS, []);
        return new PackThresholds(
            $levels['charge'] ?? PackThresholds::DEFAULT_CHARGE,
            $levels['empty'] ?? $this->consoleLevel($systemId) ?? PackThresholds::DEFAULT_EMPTY,
        );
    }

    /** The "empty" level the arena has set, null while it follows the console. */
    public function ownEmptyLevel(): ?int {
        /** @var array{empty?: int|null} $levels */
        $levels = (array) Info::get(self::LEVELS, []);
        return $levels['empty'] ?? null;
    }

    public function save(int $charge, ?int $empty): void {
        Info::set(self::LEVELS, [
            'charge' => max(0, min(9, $charge)),
            'empty'  => $empty === null ? null : max(0, min(9, $empty)),
        ]);
    }

    public function consoleLevel(int $systemId): ?int {
        $level = Info::get(self::CONSOLE . $systemId);
        return is_int($level) ? $level : null;
    }

    public function saveConsoleLevel(int $systemId, int $level): void {
        if ($this->consoleLevel($systemId) !== $level) {
            Info::set(self::CONSOLE . $systemId, $level);
        }
    }
}
