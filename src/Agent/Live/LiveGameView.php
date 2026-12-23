<?php

declare(strict_types=1);

namespace App\Agent\Live;

use App\Services\GenderService;
use App\Services\NameInflectionService;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * What a screen shows of a live game (LAC-91): the stored {@see LiveGameState} read at one moment. The clock-dependent
 * parts, the remaining time and the freshness of the feed, are worked out here once so that the gate screen, the
 * operator panel and `GET /api/live/{id}` agree and the browser only draws.
 *
 * The bus carries positions and hits, never scores. Hits and deaths are counted from the hits; a score is computed from
 * them by the rules of the game ({@see LiveScores}) and is approximate, since not every hit arrives. Without the rules
 * there is no score, and the players stand in the order of the console's last `ranking`. With it they stand by the score:
 * on the recorded games that order is closer to the final one. The result file stays the score.
 *
 * Times in the state are the console's clock, local and without a zone. They are read in the zone of `$now`, i.e. the
 * zone LAC runs in, which is the console's (the game timer of the gate makes the same assumption).
 */
final readonly class LiveGameView
{
    /**
     * How long a timed power lasts when the console never says it ended (`off` is lost on the radio now and then); any
     * other one as {@see POWER_DEFAULT_SECONDS}. A shield has no time.
     */
    public const array POWER_SECONDS = ['spy' => 30, 'stealth' => 30, 'blast' => 20];
    public const int POWER_DEFAULT_SECONDS = 30;
    /** Phases a screen shows. `setup` is the loading of the game (the vests screen covers it), `idle` is nothing. */
    public const array SHOWN_PHASES = ['entry', 'playing', 'over', 'results'];
    /** A game that has not said anything for this long is no longer live (an agent that died mid-game). */
    public const int STALE_AFTER_SECONDS = 600;
    /** The agent sends a heartbeat every 15 s: silent for longer than this, the screen does not follow the game. */
    public const int INTERRUPTED_AFTER_SECONDS = 20;

    /**
     * @param list<array{vest: int, name: string, team: int, position: int|null, code: string|null, hits: int, deaths: int, ownHits: int, score: int|null, streak: int, bestStreak: int, deadFor: float|null, hitAt: string|null, power: array{type: string, since: string, left: int|null, t: int|null, pod: int|null}|null, genitive: string, gender: string}> $players In the order to show them
     * @param list<array{team: int, name: string, players: int, hits: int, score: int|null}> $teams Best first; none in a solo game
     * @param string|null $unscored Why there are no scores: `rules` (not known) or a {@see LiveRules} reason
     * @param string|null $incompleteSince `H:i`: hits from then on may be missing from the counts
     * @param bool $awaitingResults The game is over and its result file is not imported yet, within the set time
     * @param array<int, string> $mines The names of the minipods by their unit, where the result file has one
     * @param list<array{seq: int, t: int, team: int|null, vest: int|null, taken: int|null}> $lives What minipods took
     */
    public function __construct(
        public int     $systemId,
        public string  $systemType,
        public string  $run,
        public int     $gameSeq,
        public ?string $game,
        public ?string $phase,
        public bool    $ended,
        public bool    $stale,
        public ?int    $remainingSeconds,
        public ?int    $startsInSeconds,
        public ?int    $lengthSeconds,
        public int     $hits,
        public ?string $mode,
        public bool    $partial,
        public array   $players,
        public array   $teams,
        public int     $lostEvents,
        public ?string $updatedAt,
        public ?string $unscored = 'rules',
        public ?string $incompleteSince = null,
        public bool    $interrupted = false,
        public ?int    $gameNumber = null,
        public bool    $hidden = false,
        public bool    $awaitingResults = false,
        public bool    $frozen = false,
        public ?int    $cutSeq = null,
        public ?string $cutAt = null,
        public array   $mines = [],
        public array   $lives = [],
    ) {
    }

    /**
     * Seconds to the end of a game as the console's clock says, 0 once it is over, null when unknown.
     *
     * `idle` follows the end at once, long before the results are imported: it is over, too. A game that is hit in
     * without its `playing` having arrived runs, and ends the game's length after its start; with nothing to tell the
     * end by, it counts as at its end, so that a secret end stays one.
     */
    public static function remaining(LiveGameState $state, DateTimeImmutable $now): ?int {
        if (in_array($state->phase, ['over', 'results', 'idle'], true)) {
            return 0;
        }
        // Before the start there is nothing to hide. A game joined mid-way has no phase yet, only maybe its end.
        if ($state->phase !== 'playing' && $state->hits === 0 && ($state->phase !== null || $state->plannedEnd === null)) {
            return null;
        }
        $zone = $now->getTimezone();
        $end = self::parse($state->plannedEnd, $zone);
        $minutes = $state->rules['minutes'] ?? null;
        if ($end === null && is_int($minutes)) {
            $end = self::parse($state->gameStart ?? $state->start, $zone)?->modify('+' . $minutes . ' minutes');
        }
        $remaining = $end !== null
            ? $end->getTimestamp() - $now->getTimestamp()
            : self::remainingFromCheckpoint($state, $now);
        if ($remaining === null) {
            return $state->phase === 'playing' ? null : 0;
        }
        return max(0, $remaining);
    }

    /**
     * Whether the public sees only the clock and the team names: in the last `$minutes` of a game and after it, until
     * its results are on the screen. A game without a known remaining time hides nothing.
     */
    public static function isSecret(?int $remaining, int $minutes): bool {
        return $minutes > 0 && $remaining !== null && $remaining <= $minutes * 60;
    }

    /**
     * The hidden end with the picture from before it: the players, teams and counts of `$before`, the clock and the
     * state of the feed of this view. Nobody is shown out of play, the picture stands still.
     *
     * @param self $before The view of the state from before the hidden end
     * @param int $seq The last event that state has seen
     */
    public function frozen(self $before, int $seq): self {
        return new self(
            $this->systemId,
            $this->systemType,
            $this->run,
            $this->gameSeq,
            $this->game,
            $this->phase,
            $this->ended,
            $this->stale,
            $this->remainingSeconds,
            $this->startsInSeconds,
            $this->lengthSeconds,
            $before->hits,
            $before->mode,
            $before->partial,
            array_map(static fn (array $player): array => [
                ...$player,
                'deadFor' => null,
                'hitAt'   => null,
                // Its time left would tell how long ago the picture was taken.
                'power'   => $player['power'] === null ? null : ['left' => null] + $player['power'],
            ], $before->players),
            $before->teams,
            $before->lostEvents,
            $this->updatedAt,
            $before->unscored,
            $before->incompleteSince,
            $this->interrupted,
            $before->gameNumber ?? $this->gameNumber,
            true,
            $this->awaitingResults,
            true,
            $seq,
            $before->updatedAt,
            $before->mines,
            $before->lives,
        );
    }

    /**
     * The view without anything the outcome can be told from: no players, no hits, no scores, teams by their number.
     */
    public function secret(): self {
        $teams = array_map(
            static fn (array $team): array => ['team' => $team['team'], 'name' => $team['name'], 'players' => $team['players'], 'hits' => 0, 'score' => null],
            $this->teams,
        );
        usort($teams, static fn (array $a, array $b): int => $a['team'] <=> $b['team']);
        return new self(
            $this->systemId,
            $this->systemType,
            $this->run,
            $this->gameSeq,
            $this->game,
            $this->phase,
            $this->ended,
            $this->stale,
            $this->remainingSeconds,
            $this->startsInSeconds,
            $this->lengthSeconds,
            0,
            $this->mode,
            false,
            [],
            $teams,
            0,
            $this->updatedAt,
            null,
            null,
            $this->interrupted,
            $this->gameNumber,
            true,
            $this->awaitingResults,
        );
    }

    /**
     * @param DateTimeImmutable|null $agentSeenAt The last heartbeat of the agent of the system
     * @param int $resultsWaitSeconds How long after its end a game stays on the screens while its results are not in
     * @param array<string, int> $powerSeconds How long the timed powers last without an "off", by type
     */
    public static function fromState(
        LiveGameState      $state,
        string             $systemType,
        DateTimeImmutable  $now,
        ?DateTimeImmutable $agentSeenAt = null,
        int                $resultsWaitSeconds = 0,
        ?LiveModeNames     $modeNames = null,
        array              $powerSeconds = self::POWER_SECONDS,
    ): self {
        $zone = $now->getTimezone();
        $start = self::parse($state->start, $zone);
        $plannedEnd = self::parse($state->plannedEnd, $zone);
        $phase = $state->phase;

        $remaining = self::remaining($state, $now);
        $startsIn = $phase === 'entry' && $start !== null ? max(0, $start->getTimestamp() - $now->getTimestamp()) : null;

        $updatedAt = self::parse($state->updatedAt, new DateTimeZone('UTC'));
        $stale = $updatedAt === null || $now->getTimestamp() - $updatedAt->getTimestamp() > self::STALE_AFTER_SECONDS;

        $ranking = $state->ranking ?? [];
        $heardAt = max($updatedAt?->getTimestamp() ?? 0, $agentSeenAt?->getTimestamp() ?? 0);
        $rules = $state->rules === null ? null : LiveRules::fromArray($state->rules);
        $ranked = self::ranked($ranking['players'] ?? null);
        // Rules that do not know the players of the ranking are another game's: the screen does without them.
        if ($rules !== null && ! $rules->agreesWith($ranked)) {
            $rules = null;
        }
        $scores = $rules === null
            ? null
            : LiveScores::scores($rules, $state->hitMatrix, array_map(static fn (array $power): int => $power['count'], $state->powers));
        // Nobody is out once the game is not being played, or its end is not known to be still ahead.
        $running = $phase === 'playing' && ! $state->ended && ! $stale;
        $down = $running ? self::down($state->downedAt, $rules, $now) : [];
        $powers = $running
            ? self::activePowers(
                $state->powers,
                $state->downedAt,
                $state->pods,
                $now,
                $powerSeconds,
                self::parse($state->gameStart, $zone) ?? $start,
            )
            : [];
        $players = self::players($ranked, $rules, $state->hitMatrix, $scores['players'] ?? null, $state->streaks, $down, $powers);
        $incompleteSince = self::parse($state->incompleteSince, $zone);
        // Only a game with a known result file: without its name the screens could not tell that the results are in.
        $overAt = self::parse($state->overAt, $zone);
        $awaitingResults = $state->game !== null && $overAt !== null && ! $state->resultsImported
            && in_array($phase, ['over', 'results', 'idle'], true)
            && $now->getTimestamp() - $overAt->getTimestamp() <= $resultsWaitSeconds;
        // The console is `idle` long before the import, and its agent may be silent meanwhile: the game stays over.
        if ($awaitingResults) {
            $phase = $phase === 'idle' ? 'over' : $phase;
            $stale = false;
        }

        // The console and the rules give the code of the mode; without the names it stays.
        $mode = is_string($ranking['mode'] ?? null) && $ranking['mode'] !== '' ? $ranking['mode'] : $rules?->mode;
        if ($mode !== null && $modeNames !== null) {
            $mode = $modeNames->name($mode);
        }

        return new self(
            $state->systemId,
            $systemType,
            $state->run,
            $state->gameSeq,
            $state->game,
            $phase,
            $state->ended,
            $stale,
            $remaining,
            $startsIn,
            $start !== null && $plannedEnd !== null ? max(0, $plannedEnd->getTimestamp() - $start->getTimestamp()) : null,
            $state->hits,
            $mode,
            $state->partial,
            $players,
            self::teams($ranking['teams'] ?? null, $rules, $players, $scores['teams'] ?? null),
            $state->lostEvents,
            $state->updatedAt,
            $scores !== null ? null : ($rules->unsupported ?? 'rules'),
            $incompleteSince?->setTimezone($zone)->format('H:i'),
            ! $awaitingResults && $now->getTimestamp() - $heardAt > self::INTERRUPTED_AFTER_SECONDS,
            $rules?->gameNumber,
            awaitingResults: $awaitingResults,
            mines: $rules->mines ?? [],
            lives: self::lives($state->lives, self::parse($state->gameStart, $zone) ?? $start, $zone),
        );
    }

    /**
     * Whether a gate screen has something to show: the game is in a phase worth showing and the feed is alive.
     * The `results` phase counts until the result file is imported and the results screen takes over.
     */
    public function isShown(): bool {
        return ! $this->stale && $this->phase !== null && in_array($this->phase, self::SHOWN_PHASES, true);
    }

    /**
     * Identifies the game on the screen: a reload of the same game keeps the screen (and its polling) as it is.
     */
    public function screenKey(): string {
        return $this->systemId . '/' . $this->run . '/' . $this->gameSeq;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array {
        return [
            'systemId'         => $this->systemId,
            'systemType'       => $this->systemType,
            'run'              => $this->run,
            'gameSeq'          => $this->gameSeq,
            'game'             => $this->game,
            'phase'            => $this->phase,
            'ended'            => $this->ended,
            'stale'            => $this->stale,
            'shown'            => $this->isShown(),
            'remainingSeconds' => $this->remainingSeconds,
            'startsInSeconds'  => $this->startsInSeconds,
            'lengthSeconds'    => $this->lengthSeconds,
            'hits'             => $this->hits,
            'mode'             => $this->mode,
            'partial'          => $this->partial,
            'players'          => $this->players,
            'teams'            => $this->teams,
            'lostEvents'       => $this->lostEvents,
            // In the hidden end nothing later than the picture is told, not even when the last event came.
            'updatedAt'        => $this->hidden ? $this->cutAt : $this->updatedAt,
            'unscored'         => $this->unscored,
            'incompleteSince'  => $this->incompleteSince,
            'interrupted'      => $this->interrupted,
            'gameNumber'       => $this->gameNumber,
            'hidden'           => $this->hidden,
            'frozen'           => $this->frozen,
            'mines'            => $this->mines,
            'lives'            => $this->lives,
        ];
    }

    /**
     * @param list<array{seq: int, at: string, team: int|null, vest: int|null, taken: int|null}> $lives
     *
     * @return list<array{seq: int, t: int, team: int|null, vest: int|null, taken: int|null}> `t` is the game time, as
     *     the hits have it
     */
    private static function lives(array $lives, ?DateTimeImmutable $gameStart, DateTimeZone $zone): array {
        $taken = [];
        foreach ($lives as ['seq' => $seq, 'at' => $at, 'team' => $team, 'vest' => $vest, 'taken' => $amount]) {
            $time = self::parse($at, $zone);
            if ($gameStart !== null && $time !== null) {
                $taken[] = [
                    'seq'   => $seq,
                    't'     => $time->getTimestamp() - $gameStart->getTimestamp(),
                    'team'  => $team,
                    'vest'  => $vest,
                    'taken' => $amount,
                ];
            }
        }
        return $taken;
    }

    /**
     * The powers on the packs now. A shield lasts until it is used up: the next hit on its pack (none is logged while
     * it holds). The others end after their time when no "off" came; a death does not end them.
     *
     * @param array<int, array{type: string, at: string, off: string|null, count: int, pod: int|null, stray: bool}> $powers
     * @param array<int, string> $downedAt
     * @param array<int, array<string, int>> $pods Times of the timed powers by the pod's unit and type
     * @param array<string, int> $seconds Times of the timed powers by type, where no pod of the game says
     *
     * @return array<int, array{type: string, since: string, left: int|null, t: int|null, pod: int|null}> By vest; `left`
     *     is null for a shield, `t` is the game time of the pickup, as the hits have it
     */
    private static function activePowers(
        array              $powers,
        array              $downedAt,
        array              $pods,
        DateTimeImmutable  $now,
        array              $seconds,
        ?DateTimeImmutable $gameStart,
    ): array {
        $active = [];
        foreach ($powers as $vest => $power) {
            $since = self::parse($power['at'], $now->getTimezone());
            if ($power['off'] !== null || $since === null) {
                continue;
            }
            $shield = $power['type'] === 'shield';
            // The console's times are whole seconds: one of grace.
            // The pod's profile says it; else any pod of the game with that power; else the installation's setting.
            $known = $pods;
            if ($power['stray']) {
                unset($known[$power['pod'] ?? 0]);
            }
            $time = $known[$power['pod'] ?? 0][$power['type']]
                ?? array_column($known, $power['type'])[0]
                ?? $seconds[$power['type']]
                ?? self::POWER_DEFAULT_SECONDS;
            $left = $shield ? null : $since->getTimestamp() + $time + 1 - $now->getTimestamp();
            if (($shield && ($downedAt[$vest] ?? '') > $power['at']) || ($left !== null && $left <= 0)) {
                continue;
            }
            $active[$vest] = [
                'type'  => $power['type'],
                'since' => $since->format(DATE_ATOM),
                'left'  => $left,
                't'     => $gameStart === null ? null : $since->getTimestamp() - $gameStart->getTimestamp(),
                'pod'   => $power['pod'],
            ];
        }
        return $active;
    }

    /**
     * The players whose pack is out now, by vest: the seconds left of it and the console's time of the hit. A hit of a
     * late batch or a page loaded in the middle shows only the rest. Without rules that say the time, nobody is out.
     *
     * @param array<int, string> $downedAt
     * @return array<int, array{float, string}>
     */
    private static function down(array $downedAt, ?LiveRules $rules, DateTimeImmutable $now): array {
        $down = [];
        $moment = (float) $now->format('U.u');
        foreach ($downedAt as $vest => $at) {
            $seconds = $rules->players[$vest]['hitSeconds'] ?? null;
            $hit = $seconds === null ? null : self::parse($at, $now->getTimezone());
            if ($hit === null) {
                continue;
            }
            // The console's times are whole seconds: the middle of the second is the best guess.
            $rest = $hit->getTimestamp() + .5 + $seconds - $moment;
            if ($rest > 0) {
                $down[$vest] = [round($rest, 1), $at];
            }
        }
        return $down;
    }

    /**
     * The `remaining` event of the console is a checkpoint (at 5 min and 1 min), good enough when the planned end of
     * the game is unknown.
     */
    private static function remainingFromCheckpoint(LiveGameState $state, DateTimeImmutable $now): ?int {
        if ($state->remainingSeconds === null) {
            return null;
        }
        $at = self::parse($state->remainingAt, $now->getTimezone());
        if ($at === null) {
            return null;
        }
        return $state->remainingSeconds - ($now->getTimestamp() - $at->getTimestamp());
    }

    public static function parse(?string $time, DateTimeZone $zone): ?DateTimeImmutable {
        if ($time === null || $time === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($time, $zone);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The players of the console's last `ranking`, in its order.
     *
     * @return list<array{vest: int, name: string, team: int, position: int|null, code: string|null}>
     */
    private static function ranked(mixed $players): array {
        if ( ! is_array($players)) {
            return [];
        }
        $result = [];
        foreach ($players as $player) {
            if ( ! is_array($player) || ! is_int($player['vest'] ?? null)) {
                continue;
            }
            $position = $player['position'] ?? null;
            $code = $player['code'] ?? null;
            $result[] = [
                'vest'     => $player['vest'],
                'name'     => is_string($player['name'] ?? null) ? $player['name'] : '',
                'team'     => is_int($player['team'] ?? null) ? $player['team'] : 0,
                'position' => is_int($position) && $position > 0 ? $position : null,
                'code'     => is_string($code) && preg_match('/^\d+-[A-Z\d]{5}$/', $code) === 1 ? $code : null,
            ];
        }
        return $result;
    }

    /**
     * Everybody in the game (of the ranking, of the rules, hit or hitting) with their counts, in the order to show.
     *
     * @param list<array{vest: int, name: string, team: int, position: int|null, code: string|null}> $ranked
     * @param array<int, array<int, int>> $matrix
     * @param array<int, int>|null $scores
     * @param array<int, array{int, int}> $streaks
     * @param array<int, array{float, string}> $down
     * @param array<int, array{type: string, since: string, left: int|null, t: int|null, pod: int|null}> $powers
     * @return list<array{vest: int, name: string, team: int, position: int|null, code: string|null, hits: int, deaths: int, ownHits: int, score: int|null, streak: int, bestStreak: int, deadFor: float|null, hitAt: string|null, power: array{type: string, since: string, left: int|null, t: int|null, pod: int|null}|null, genitive: string, gender: string}>
     */
    private static function players(array $ranked, ?LiveRules $rules, array $matrix, ?array $scores, array $streaks, array $down, array $powers): array {
        $counts = LiveScores::counts($matrix, $rules);
        $byVest = [];
        foreach ($ranked as $player) {
            $byVest[$player['vest']] = $player;
        }
        foreach (array_keys(($rules->players ?? []) + $counts) as $vest) {
            $byVest[$vest] ??= [
                'vest'     => $vest,
                'name'     => $rules->players[$vest]['name'] ?? '',
                'team'     => $rules->players[$vest]['team'] ?? 0,
                'position' => null,
                'code'     => null,
            ];
        }

        $players = [];
        foreach ($byVest as $vest => $player) {
            // The account of the loaded game; the console's name of the player wins, it is the one in the arena.
            $player['code'] = $rules->players[$vest]['code'] ?? $player['code'];
            $player['hits'] = $counts[$vest]['hits'] ?? 0;
            $player['deaths'] = $counts[$vest]['deaths'] ?? 0;
            $player['ownHits'] = $counts[$vest]['hitsOwn'] ?? 0;
            $player['score'] = $scores === null ? null : $scores[$vest] ?? 0;
            $player['streak'] = $streaks[$vest][0] ?? 0;
            $player['bestStreak'] = $streaks[$vest][1] ?? 0;
            $player['deadFor'] = $down[$vest][0] ?? null;
            $player['hitAt'] = $down[$vest][1] ?? null;
            $player['power'] = $powers[$vest] ?? null;
            // The forms of the name a notice needs, as the highlights take them: the browser inflects nothing.
            $player['genitive'] = NameInflectionService::czechGenitive($player['name']) ?? '';
            $player['gender'] = GenderService::rankWord($player['name'])->value;
            $players[] = $player;
        }

        if ($scores !== null) {
            usort(
                $players,
                static fn (array $a, array $b): int => [$b['score'], $b['hits'], $a['deaths'], $a['vest']]
                    <=> [$a['score'], $a['hits'], $b['deaths'], $b['vest']],
            );
            $position = 0;
            $previous = null;
            foreach ($players as $index => $player) {
                if ($player['score'] !== $previous) {
                    $position = $index + 1;
                    $previous = $player['score'];
                }
                $players[$index]['position'] = $position;
            }
        }
        return $players;
    }

    /**
     * @param list<array{vest: int, name: string, team: int, position: int|null, code: string|null, hits: int, deaths: int, ownHits: int, score: int|null, streak: int, bestStreak: int, deadFor: float|null, hitAt: string|null, power: array{type: string, since: string, left: int|null, t: int|null, pod: int|null}|null, genitive: string, gender: string}> $players
     * @param array<int, int>|null $scores
     * @return list<array{team: int, name: string, players: int, hits: int, score: int|null}>
     */
    private static function teams(mixed $ranked, ?LiveRules $rules, array $players, ?array $scores): array {
        if ($rules?->solo === true) {
            return [];
        }
        $names = $rules->teams ?? [];
        foreach (is_array($ranked) ? $ranked : [] as $team) {
            if (is_array($team) && is_int($team['team'] ?? null) && is_string($team['name'] ?? null) && $team['name'] !== '') {
                $names[$team['team']] = $team['name'];
            }
        }
        $teams = [];
        foreach ($players as $player) {
            $number = $player['team'];
            $teams[$number] ??= [
                'team'    => $number,
                'name'    => $names[$number] ?? '',
                'players' => 0,
                'hits'    => 0,
                'score'   => $scores === null ? null : $scores[$number] ?? 0,
            ];
            $teams[$number]['players']++;
            $teams[$number]['hits'] += $player['hits'];
        }
        // One team is a solo game.
        if (count($teams) < 2) {
            return [];
        }
        $teams = array_values($teams);
        usort($teams, static fn (array $a, array $b): int => [$b['score'], $b['hits'], $a['team']] <=> [$a['score'], $a['hits'], $b['team']]);
        return $teams;
    }
}
