<?php

declare(strict_types=1);

namespace App\Packs;

use App\Models\System;
use App\Models\SystemType;
use App\Services\EventService;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use Psr\Clock\ClockInterface;

/**
 * Where the facts about the packs come from: the agent's `packs` message and the result files at their import (the
 * drop-outs are read from the stored timelines).
 */
readonly class PackIntake
{
    /** Vest numbers of packs; higher units are minipods. */
    private const int MAX_VEST = 52;

    public function __construct(
        private PackRepository $repository,
        private PackSettings   $settings,
        private ClockInterface $clock,
        private ?EventService  $events = null,
    ) {
    }

    /**
     * @param array<string, mixed> $message A `packs` message: the console's pack table now
     */
    public function packs(int $systemId, array $message): void {
        $levels = [];
        $console = [];
        foreach (is_array($message['packs'] ?? null) ? $message['packs'] : [] as $pack) {
            $vest = is_array($pack) ? ($pack['vest'] ?? null) : null;
            $level = is_array($pack) ? ($pack['battery'] ?? null) : null;
            if (is_int($vest) && $vest >= 1 && $vest <= self::MAX_VEST && is_int($level) && $level >= 0 && $level <= 9) {
                $levels[$vest] = $level;
            }
            if (is_int($vest) && $vest >= 1 && $vest <= self::MAX_VEST) {
                $known = [
                    'lastContact'  => is_string($pack['lastContact'] ?? null) ? $this->time($pack['lastContact']) : null,
                    'batteryDate'  => self::date($pack['batteryDate'] ?? null),
                    'cableDate'    => self::date($pack['cableDate'] ?? null),
                    'assemblyDate' => self::date($pack['powerAssemblyDate'] ?? null),
                ];
                if (array_filter($known) !== []) {
                    $console[$vest] = $known;
                }
            }
        }
        // When the contacts were read: a message without any (the database), or with the ones known already (an agent
        // that sends its last reading again), says nothing new about them.
        $known = $this->repository->console($systemId);
        $contacted = array_any(
            $console,
            static fn (array $pack, int $vest): bool => $pack['lastContact'] !== null
                && $pack['lastContact']->getTimestamp() !== ($known[$vest]['lastContact'] ?? null)?->getTimestamp(),
        );
        $this->repository->saveConsole($systemId, $console);
        if ($contacted) {
            $this->settings->saveContactsReadAt($systemId, $this->time($message['at'] ?? null));
        }
        if ($levels !== []) {
            $this->repository->saveLevels($systemId, $levels, $this->time($message['at'] ?? null));
        }
        $warnAt = $message['warnAt'] ?? null;
        if (is_int($warnAt) && $warnAt >= 0 && $warnAt <= 9) {
            $this->settings->saveConsoleLevel($systemId, $warnAt);
        }
        $this->announce();
    }

    /**
     * The packs of an imported game: a loaded vest without a `PACKX` row in the file sent no results. The console
     * usually leaves such a vest out of the file altogether, so LAC's own list of the loaded vests (in the group's
     * note) counts too.
     *
     * @param SystemType $type The game system the file belongs to
     * @param string $path The result file
     * @param array<mixed> $loadedByLac The vests LAC loaded, from the game's checked metadata (a note of another game
     *                                  must not name vests of this one)
     */
    public function results(
        SystemType        $type,
        string            $path,
        string            $content,
        string            $gameCode,
        DateTimeInterface $startedAt,
        DateTimeInterface $playedAt,
        array             $loadedByLac = [],
    ): void {
        preg_match_all('/^\s*PACK\{\s*(\d+)\s*,/m', $content, $loaded);
        preg_match_all('/^\s*PACKX\{\s*(\d+)\s*,/m', $content, $sent);
        // Nothing downloaded is not a result of the packs.
        $systemId = $sent[1] === [] ? null : $this->system($type, $path);
        if ($systemId === null) {
            return;
        }
        $sent = array_flip(array_map(intval(...), $sent[1]));
        $lost = [];
        foreach ([...$loaded[1], ...$loadedByLac] as $vest) {
            $lost[(int) $vest] = ! isset($sent[(int) $vest]);
        }
        $this->repository->saveGame($systemId, $gameCode, basename($path), $startedAt, $playedAt, $lost);
    }

    /**
     * Tells the open overviews that what they show has changed. After an import this comes last, when the game's timeline
     * (its drop-outs) is stored too.
     */
    public function announce(): void {
        $this->events?->trigger('packs-changed', '');
    }

    /** The system of an agent's upload or whose results folder holds the file; with one system of the type, that one. */
    private function system(SystemType $type, string $path): ?int {
        // An upload the agent sent inline has no folder: `agent://<system id>/<file>`.
        if (preg_match('#^agent://(\d+)/#', $path, $match) === 1) {
            return (int) $match[1];
        }
        $systems = System::getForType($type);
        if (count($systems) === 1) {
            return array_values($systems)[0]->id;
        }
        $folder = realpath(dirname($path));
        foreach ($systems as $system) {
            if ($folder !== false && $system->resultsDir !== '' && realpath($system->resultsDir) === $folder) {
                return $system->id;
            }
        }
        return null;
    }

    private static function date(mixed $date): ?string {
        return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null;
    }

    /** An agent's time (RFC 3339) in the server's zone; the server's own when it gives none. */
    private function time(mixed $at): DateTimeImmutable {
        $now = $this->clock->now();
        if (is_string($at) && $at !== '') {
            try {
                return new DateTimeImmutable($at)->setTimezone(new DateTimeZone(date_default_timezone_get()));
            } catch (Exception) {
                // Not a time: take the server's.
            }
        }
        return $now->setTimezone(new DateTimeZone(date_default_timezone_get()));
    }
}
