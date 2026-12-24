<?php

declare(strict_types=1);

namespace App\Packs;

use App\Core\Info;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * The warning levels, set on the pack overview. The "empty" level follows the console's own `battery_warning_level`
 * (as the agent reports it) until the arena sets one.
 */
readonly class PackSettings
{
    private const string LEVELS = 'packs-levels';
    private const string READING = 'packs-reading-';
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

    /**
     * The last `packs` message of the system: when the agent read the console, and whether from its System Use window.
     *
     * @return array{at: DateTimeImmutable, systemUse: bool}|null
     */
    public function reading(int $systemId): ?array {
        $reading = Info::get(self::READING . $systemId);
        if ( ! is_array($reading) || ! is_int($reading['at'] ?? null)) {
            return null;
        }
        return [
            'at'        => new DateTimeImmutable('@' . $reading['at'])->setTimezone(new DateTimeZone(date_default_timezone_get())),
            'systemUse' => ($reading['systemUse'] ?? false) === true,
        ];
    }

    public function saveReading(int $systemId, DateTimeInterface $at, bool $systemUse): void {
        Info::set(self::READING . $systemId, ['at' => $at->getTimestamp(), 'systemUse' => $systemUse]);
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
