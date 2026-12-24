<?php

declare(strict_types=1);

namespace App\Packs;

use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveStateStore;
use App\Models\System;
use App\Models\SystemType;
use App\Tools\GameLoading\LasermaxxLoadData;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use Psr\Clock\ClockInterface;

/**
 * Where the facts about the packs come from: the agent's `packs` message and `noShots` events, and the result files at
 * their import.
 */
readonly class PackIntake
{
    /** Vest numbers of packs; higher units are minipods. */
    private const int MAX_VEST = 52;

    public function __construct(
        private PackRepository $repository,
        private PackSettings   $settings,
        private LiveStateStore $live,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<string, mixed> $message A `packs` message: the console's pack table now
     */
    public function packs(int $systemId, array $message): void {
        $levels = [];
        foreach (is_array($message['packs'] ?? null) ? $message['packs'] : [] as $pack) {
            $vest = is_array($pack) ? ($pack['vest'] ?? null) : null;
            $level = is_array($pack) ? ($pack['battery'] ?? null) : null;
            if (is_int($vest) && $vest >= 1 && $vest <= self::MAX_VEST && is_int($level) && $level >= 0 && $level <= 9) {
                $levels[$vest] = $level;
            }
        }
        if ($levels !== []) {
            $this->repository->saveLevels($systemId, $levels, $this->time($message['at'] ?? null));
        }
        $warnAt = $message['warnAt'] ?? null;
        if (is_int($warnAt) && $warnAt >= 0 && $warnAt <= 9) {
            $this->settings->saveConsoleLevel($systemId, $warnAt);
        }
    }

    /**
     * The `noShots` events of a batch: the console's row "pack N fired no shots yet". From a pack that has already hit
     * somebody in this game it means the pack dropped out and came back; before its first hit it says nothing.
     *
     * @param list<LiveEvent> $events A batch the live intake has not taken yet: its game state has the hits of the
     *                                earlier batches, the batch's own count in their order
     */
    public function liveEvents(int $systemId, string $run, array $events): void {
        /** @var array<int, array<int, bool>> $hitters Vests that have hit, by game */
        $hitters = [];
        foreach ($events as $event) {
            if ($event->gameSeq === null || ($event->event !== 'hit' && $event->event !== 'noShots')) {
                continue;
            }
            $vest = $event->data[$event->event === 'hit' ? 'shooter' : 'vest'] ?? null;
            if ( ! is_int($vest) || $vest < 1 || $vest > self::MAX_VEST) {
                continue;
            }
            if ( ! isset($hitters[$event->gameSeq])) {
                $game = $this->live->game($systemId, $run, $event->gameSeq);
                $hitters[$event->gameSeq] = [];
                foreach ($game->streaks ?? [] as $hitter => [, $best]) {
                    if ($best > 0) {
                        $hitters[$event->gameSeq][$hitter] = true;
                    }
                }
            }
            if ($event->event === 'hit') {
                $hitters[$event->gameSeq][$vest] = true;
                continue;
            }
            if ( ! isset($hitters[$event->gameSeq][$vest])) {
                continue;
            }
            $this->repository->saveDropout(
                $systemId,
                $run,
                $event->seq,
                $event->gameSeq,
                $event->game,
                $vest,
                $this->time($event->data['at'] ?? $event->at),
                ($event->data['afterEnd'] ?? false) === true,
            );
        }
    }

    /**
     * The packs of an imported game: a loaded vest without a `PACKX` row in the file sent no results. The console
     * usually leaves such a vest out of the file altogether, so LAC's own list of the loaded vests (in the group's
     * note) counts too.
     *
     * @param SystemType $type The game system the file belongs to
     * @param string $path The result file
     */
    public function results(
        SystemType        $type,
        string            $path,
        string            $content,
        string            $gameCode,
        DateTimeInterface $startedAt,
        DateTimeInterface $playedAt,
    ): void {
        preg_match_all('/^\s*PACK\{\s*(\d+)\s*,/m', $content, $loaded);
        preg_match_all('/^\s*PACKX\{\s*(\d+)\s*,/m', $content, $sent);
        // Nothing downloaded is not a result of the packs.
        $systemId = $sent[1] === [] ? null : $this->system($type, $path);
        if ($systemId === null) {
            return;
        }
        $sent = array_flip(array_map(intval(...), $sent[1]));
        preg_match('/^\s*GROUP\{[^,]*,([^,}]*)/m', $content, $group);
        $loadedByLac = LasermaxxLoadData::decodeMeta(trim($group[1] ?? ''))['vests'] ?? [];
        $lost = [];
        foreach ([...$loaded[1], ...(is_array($loadedByLac) ? $loadedByLac : [])] as $vest) {
            $lost[(int) $vest] = ! isset($sent[(int) $vest]);
        }
        $this->repository->saveGame($systemId, $gameCode, basename($path), $startedAt, $playedAt, $lost);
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
