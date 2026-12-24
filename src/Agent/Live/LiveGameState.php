<?php

declare(strict_types=1);

namespace App\Agent\Live;

use DateTimeImmutable;

/**
 * What the live events say about one game of one agent run: the state the gate and operator screens draw from. It is
 * rebuilt from the events as they arrive and lives in Redis for a few hours, no longer than a game is interesting.
 *
 * Times inside it are the console's clock, local and without a zone, as the bus delivers them.
 */
final readonly class LiveGameState
{
    /** The screen writes each into its log at once; more than these are never new to it. */
    private const int MAX_LIVES_KEPT = 20;
    private const int MAX_PICKUPS_KEPT = 100;
    /** A pack reports its count within 6 s of a pod's command to it: a later report is of a later command. */
    private const int RECEIPT_SECONDS = 10;

    /** The phases the LMXlink bus state machine of the agent reports. */
    public const array PHASES = ['idle', 'setup', 'entry', 'playing', 'over', 'results'];

    /**
     * @param string|null $phase `idle`, `setup`, `entry`, `playing`, `over` or `results`
     * @param array<string, mixed>|null $ranking The last `ranking` payload (mode, players, teams)
     * @param int $lostEvents Events the agent numbered that never arrived (gaps in `seq`)
     * @param array<int, array<int, int>> $hitMatrix Hits of the game by shooter and target vest
     * @param array<string, mixed>|null $rules The {@see LiveRules} of the game, as an array
     * @param string|null $incompleteSince When hits of the game may first have been missed; null when the feed has seen it all
     * @param string|null $lastAt The console's time of the last event
     * @param string|null $rulesVersion The version of the result file last read for the rules, readable or not
     * @param array<int, array{int, int}> $streaks By vest: hits on opponents in a row without being hit or hitting a teammate, now and at best
     * @param string|null $overAt When LAC heard of the end of the game
     * @param bool $resultsImported The results of the game are settled: imported, or there are none
     * @param array<int, string> $downedAt By vest: the console's time of the latest hit that put the pack out
     * @param array<string, mixed>|null $frozen The state of the last moment before the hidden end, empty when the game
     *     was not seen before it; null while the game has had no event in its hidden end
     * @param array<int, array{type: string, at: string, off: string|null, count: int, pod: int|null, stray: bool}> $powers By vest: the power the pack
     *     got last (the console's local time of its "on" and "off"), and how many it has picked up
     * @param array<int, array{type: string, at: string, pod: int|null, stray: bool}> $unconfirmed By vest: a team's
     *     pickup nothing has shown the pack got yet: no points and no power until an "off" or the lives of the pack do
     * @param list<array{seq: int, at: string, vest: int, type: string, pod: int|null, unconfirmed: bool}> $pickups The
     *     last pickups, for the hit log
     * @param array<int, array<string, int>> $pods Seconds the timed powers last, by the unit of the minipod and the power
     * @param list<array{seq: int, at: string, team: int|null, vest: int|null, taken: int|null}> $lives What minipods
     *     took from the packs
     */
    public function __construct(
        public int     $systemId,
        public string  $run,
        public int     $gameSeq,
        public ?string $game = null,
        public ?string $phase = null,
        public ?string $start = null,
        public ?string $plannedEnd = null,
        public ?int    $remainingSeconds = null,
        public ?string $remainingAt = null,
        public ?int    $scoresSeconds = null,
        public int     $hits = 0,
        public ?int    $lastHitT = null,
        public ?array  $ranking = null,
        public int     $lastSeq = 0,
        public int     $lostEvents = 0,
        public bool    $ended = false,
        public ?string $updatedAt = null,
        public ?string $gameStart = null,
        public bool    $partial = false,
        public array   $hitMatrix = [],
        public ?array  $rules = null,
        public ?string $incompleteSince = null,
        public ?string $lastAt = null,
        public array   $streaks = [],
        public ?string $rulesVersion = null,
        public ?string $overAt = null,
        public bool    $resultsImported = false,
        public array   $downedAt = [],
        public ?array  $frozen = null,
        public array   $powers = [],
        public array   $pods = [],
        public array   $lives = [],
        public array   $unconfirmed = [],
        public array   $pickups = [],
    ) {
    }

    /**
     * Apply one event. The caller has made sure it is new (not a repeat) and counted the gap before it.
     */
    public function apply(LiveEvent $event, string $now, int $lost = 0, bool $missed = false): self {
        $data = $event->data;
        $at = is_string($data['at'] ?? null) ? $data['at'] : $event->at;
        // Everything of the game is seen only from its start on; a `playing` of an agent that joined it late is not one.
        // A `playing` repeated during the game (its end moved) is not a start either.
        $atStart = $event->event === 'phase' && in_array($data['phase'] ?? null, ['setup', 'entry', 'playing'], true)
            && ($data['reason'] ?? null) !== 'joined-mid-game'
            && ! ($data['phase'] === 'playing' && ($this->phase === 'playing' || $this->hits > 0));
        $incompleteSince = $this->incompleteSince;
        if (
            $incompleteSince === null
            && (
                $event->partial
                || ($this->lastSeq === 0 && ! $atStart)
                || ($missed && ! $atStart)
            )
        ) {
            $incompleteSince = $this->lastAt ?? $at;
        }
        $hitMatrix = $this->hitMatrix;
        $streaks = $this->streaks;
        $overAt = $this->overAt;
        $downedAt = $this->downedAt;
        $powers = $this->powers;
        $unconfirmed = $this->unconfirmed;
        $pickups = $this->pickups;
        $state = [
            'game'          => $event->game ?? $this->game,
            'phase'         => $this->phase,
            'start'         => $this->start,
            'plannedEnd'    => $this->plannedEnd,
            'remainingSeconds' => $this->remainingSeconds,
            'remainingAt'   => $this->remainingAt,
            'scoresSeconds' => $this->scoresSeconds,
            'hits'          => $this->hits,
            'lastHitT'      => $this->lastHitT,
            'ranking'       => $this->ranking,
            'ended'         => $this->ended,
        ];

        switch ($event->event) {
            case 'phase':
                $phase = $data['phase'] ?? null;
                if ( ! is_string($phase) || ! in_array($phase, self::PHASES, true)) {
                    // Not a phase of the console: the event says nothing about this game, it keeps its phase and its end.
                    break;
                }
                $state['phase'] = $phase;
                $state['start'] = is_string($data['start'] ?? null) ? $data['start'] : $this->start;
                $state['plannedEnd'] = is_string($data['plannedEnd'] ?? null) ? $data['plannedEnd'] : $this->plannedEnd;
                // A new game begins in `setup`: a repeated phase of an old one must not revive it.
                $state['ended'] = in_array($phase, ['results', 'idle'], true);
                // The end of a game that was played; a cancelled loading or arming goes to `idle` without one.
                if (in_array($phase, ['over', 'results'], true) || ($phase === 'idle' && $this->phase === 'playing')) {
                    $overAt ??= $now;
                }
                break;
            case 'remaining':
                if (is_int($data['seconds'] ?? null)) {
                    $state['remainingSeconds'] = $data['seconds'];
                    $state['remainingAt'] = is_string($data['at'] ?? null) ? $data['at'] : $event->at;
                }
                break;
            case 'hit':
                $state['lastHitT'] = is_int($data['t'] ?? null) ? $data['t'] : $this->lastHitT;
                // Hits before the start do not count; late ones (the packs upload after the end) do.
                $shooter = $data['shooter'] ?? null;
                $target = $data['target'] ?? null;
                $counts = ($data['t'] ?? 0) >= 0 && ($shooter === null || $shooter !== $target);
                $mineShoots = is_int($shooter) && LiveScores::isMine($shooter);
                $mineShot = is_int($target) && LiveScores::isMine($target);
                // The total agrees with the players' sum: no hit on or by a mine.
                $state['hits'] = $this->hits + (int) ($counts && ! $mineShoots && ! $mineShot);
                // Also a teammate's hit puts a pack out; a late batch brings older hits.
                $hitAt = $data['at'] ?? null;
                if ($counts && is_int($target) && is_string($hitAt) && $hitAt > ($downedAt[$target] ?? '')) {
                    $downedAt[$target] = $hitAt;
                }
                if ($counts && is_int($shooter) && is_int($target)) {
                    $hitMatrix[$shooter][$target] = ($hitMatrix[$shooter][$target] ?? 0) + 1;
                    // Being hit ends a streak, also by a teammate or a mine; so does hitting a teammate, for the one
                    // who did. A hit on a mine neither ends nor raises one. A late one, from before the last time the
                    // pack was out, ended the streak of then.
                    if ( ! $mineShot && ! (is_string($hitAt) && $hitAt < ($downedAt[$target] ?? ''))) {
                        $streaks[$target] = [0, $streaks[$target][1] ?? 0];
                    }
                    // A late batch may bring a hit made before the shooter was hit: it belongs to the streak that ended.
                    $late = is_string($hitAt) && $hitAt < ($downedAt[$shooter] ?? '');
                    if ( ! $late && ! $mineShoots && ! $mineShot) {
                        $current = $this->teammates($shooter, $target) ? 0 : ($streaks[$shooter][0] ?? 0) + 1;
                        $streaks[$shooter] = [$current, max($current, $streaks[$shooter][1] ?? 0)];
                    }
                }
                break;
            case 'pods':
                $state['pods'] = self::podDurations($data);
                break;
            case 'lives':
                $state['lives'] = self::livesTaken($this->lives, $event);
                // The pack reports its count, or loses lives, right after a pod's command: it is within the pod's reach, so
                // it got the pickup of that command. A later report is of a later command, whose own pickup may still
                // be on its way, and says nothing of an older one.
                $vest = $data['vest'] ?? null;
                if (is_int($vest) && is_string($data['at'] ?? null) && isset($unconfirmed[$vest])) {
                    $seconds = strtotime(substr($data['at'], 0, 19)) - strtotime($unconfirmed[$vest]['at']);
                    if ($seconds >= 0 && $seconds <= self::RECEIPT_SECONDS) {
                        [$powers, $unconfirmed] = self::confirmed($powers, $unconfirmed, $vest, substr($data['at'], 0, 19));
                    }
                }
                break;
            case 'power':
                [$powers, $unconfirmed, $pickups] = self::powered($powers, $unconfirmed, $pickups, $event);
                break;
            case 'ranking':
                $ranking = $data['ranking'] ?? null;
                $state['ranking'] = is_array($ranking) ? $ranking : $this->ranking;
                break;
            case 'scores':
                $state['scoresSeconds'] = is_int($data['seconds'] ?? null) ? $data['seconds'] : $this->scoresSeconds;
                break;
            default:
                // `peers` belongs to the system, `podHit` and `card` have no screen yet.
                break;
        }

        return new self(
            $this->systemId,
            $this->run,
            $this->gameSeq,
            $state['game'],
            $state['phase'],
            $state['start'],
            $state['plannedEnd'],
            $state['remainingSeconds'],
            $state['remainingAt'],
            $state['scoresSeconds'],
            $state['hits'],
            $state['lastHitT'],
            $state['ranking'],
            max($this->lastSeq, $event->seq),
            $this->lostEvents + $lost,
            $state['ended'],
            $now,
            $event->gameStart ?? $this->gameStart,
            $this->partial || $event->partial,
            $hitMatrix,
            $this->rules,
            $incompleteSince,
            $at ?? $this->lastAt,
            $streaks,
            $this->rulesVersion,
            $overAt,
            $this->resultsImported,
            $downedAt,
            $this->frozen,
            $powers,
            $state['pods'] ?? $this->pods,
            $state['lives'] ?? $this->lives,
            $unconfirmed,
            $pickups,
        );
    }

    /**
     * Whether two vests play in one team, by the rules of the game, else by the console's ranking. A solo game (one
     * colour for everybody) has no teammates, and without either source nobody is taken for one.
     */
    private function teammates(int $first, int $second): bool {
        $rules = $this->rules === null ? null : LiveRules::fromArray($this->rules);
        // The same rules the screen takes: it drops ones that disagree with the console's ranking.
        if ($rules !== null && $rules->agreesWith((array) ($this->ranking['players'] ?? []))) {
            return ! $rules->solo && isset($rules->players[$first], $rules->players[$second])
                && $rules->players[$first]['team'] === $rules->players[$second]['team'];
        }
        $teams = array_column((array) ($this->ranking['players'] ?? []), 'team', 'vest');
        return count(array_unique($teams)) > 1 && isset($teams[$first], $teams[$second]) && $teams[$first] === $teams[$second];
    }

    /**
     * This state with the picture for the hidden end kept, decided once: at the first event that reaches the game in its
     * hidden end. `$before` is the state without that event, the last one the screens were shown. A game that shows
     * itself again (its end moved, the hidden time was made shorter) forgets the picture: the next hidden end takes its
     * own.
     */
    public function freezing(self $before, DateTimeImmutable $now, int $minutes): self {
        if ( ! LiveGameView::isSecret(LiveGameView::remaining($this, $now), $minutes)) {
            return $this->frozen === null ? $this : self::fromArray(['frozen' => null] + $this->toArray());
        }
        if ($this->frozen !== null) {
            return $this;
        }
        // A game first heard of in its hidden end has no picture from before it.
        $snapshot = $before->lastSeq > 0 ? ['frozen' => null] + $before->toArray() : [];
        return self::fromArray(['frozen' => $snapshot] + $this->toArray());
    }

    /**
     * The state after the result file of the game was read. Rules once read stay when a later read gives none (the file
     * is being written, or the share is gone).
     *
     * @param array<string, mixed>|null $rules
     */
    public function withRules(?array $rules, string $version, ?string $file = null): self {
        // Once a game is played, a later version of its file never takes players away: a download may miss packs (10 of
        // 12 once), whose hits are still hits of the game.
        if (
            ($this->hits > 0 || in_array($this->phase, ['playing', 'over', 'results'], true))
            && count((array) ($rules['players'] ?? [])) < count((array) ($this->rules['players'] ?? []))
        ) {
            $rules = null;
        }
        return self::fromArray(
            ['game' => $file ?? $this->game, 'rules' => $rules ?? $this->rules, 'rulesVersion' => $version] + $this->toArray(),
        );
    }

    public function withResultsImported(): self {
        return self::fromArray(['resultsImported' => true] + $this->toArray());
    }

    /**
     * Events of the game may have been lost before `$at`.
     */
    public function withMissed(?string $at): self {
        return self::fromArray(['incompleteSince' => $this->incompleteSince ?? $this->lastAt ?? $at] + $this->toArray());
    }

    /**
     * A game joined while it was being played: it ends when the game seen before the agent restarted was to end.
     */
    public function withPlannedEnd(string $plannedEnd): self {
        return self::fromArray(['plannedEnd' => $plannedEnd] + $this->toArray());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array {
        return [
            'systemId'         => $this->systemId,
            'run'              => $this->run,
            'gameSeq'          => $this->gameSeq,
            'game'             => $this->game,
            'phase'            => $this->phase,
            'start'            => $this->start,
            'plannedEnd'       => $this->plannedEnd,
            'remainingSeconds' => $this->remainingSeconds,
            'remainingAt'      => $this->remainingAt,
            'scoresSeconds'    => $this->scoresSeconds,
            'hits'             => $this->hits,
            'lastHitT'         => $this->lastHitT,
            'ranking'          => $this->ranking,
            'lastSeq'          => $this->lastSeq,
            'lostEvents'       => $this->lostEvents,
            'ended'            => $this->ended,
            'updatedAt'        => $this->updatedAt,
            'gameStart'        => $this->gameStart,
            'partial'          => $this->partial,
            'hitMatrix'        => $this->hitMatrix,
            'rules'            => $this->rules,
            'incompleteSince'  => $this->incompleteSince,
            'lastAt'           => $this->lastAt,
            'streaks'          => $this->streaks,
            'rulesVersion'     => $this->rulesVersion,
            'overAt'           => $this->overAt,
            'resultsImported'  => $this->resultsImported,
            'downedAt'         => $this->downedAt,
            'frozen'           => $this->frozen,
            'powers'           => $this->powers,
            'pods'             => $this->pods,
            'lives'            => $this->lives,
            'unconfirmed'      => $this->unconfirmed,
            'pickups'          => $this->pickups,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self {
        return new self(
            (int) ($data['systemId'] ?? 0),
            (string) ($data['run'] ?? ''),
            (int) ($data['gameSeq'] ?? 0),
            is_string($data['game'] ?? null) ? $data['game'] : null,
            is_string($data['phase'] ?? null) ? $data['phase'] : null,
            is_string($data['start'] ?? null) ? $data['start'] : null,
            is_string($data['plannedEnd'] ?? null) ? $data['plannedEnd'] : null,
            is_int($data['remainingSeconds'] ?? null) ? $data['remainingSeconds'] : null,
            is_string($data['remainingAt'] ?? null) ? $data['remainingAt'] : null,
            is_int($data['scoresSeconds'] ?? null) ? $data['scoresSeconds'] : null,
            (int) ($data['hits'] ?? 0),
            is_int($data['lastHitT'] ?? null) ? $data['lastHitT'] : null,
            is_array($data['ranking'] ?? null) ? $data['ranking'] : null,
            (int) ($data['lastSeq'] ?? 0),
            (int) ($data['lostEvents'] ?? 0),
            (bool) ($data['ended'] ?? false),
            is_string($data['updatedAt'] ?? null) ? $data['updatedAt'] : null,
            is_string($data['gameStart'] ?? null) ? $data['gameStart'] : null,
            (bool) ($data['partial'] ?? false),
            self::matrix($data['hitMatrix'] ?? null),
            is_array($data['rules'] ?? null) ? $data['rules'] : null,
            self::incompleteness($data),
            is_string($data['lastAt'] ?? null) ? $data['lastAt'] : null,
            self::streaks($data['streaks'] ?? null),
            is_string($data['rulesVersion'] ?? null) ? $data['rulesVersion'] : null,
            is_string($data['overAt'] ?? null) ? $data['overAt'] : null,
            (bool) ($data['resultsImported'] ?? false),
            array_map(strval(...), is_array($data['downedAt'] ?? null) ? $data['downedAt'] : []),
            // A state stored without the key (by an older LAC) says nothing of its hidden end: it shows no picture there.
            array_key_exists('frozen', $data) ? (is_array($data['frozen']) ? $data['frozen'] : null) : [],
            self::powers($data['powers'] ?? null),
            self::storedPods($data['pods'] ?? null),
            self::storedLives($data['lives'] ?? null),
            self::storedUnconfirmed($data['unconfirmed'] ?? null),
            self::storedPickups($data['pickups'] ?? null),
        );
    }

    /**
     * A game stored before hits were counted (an upgrade during a game) has none of the hits it had seen.
     *
     * @param array<string, mixed> $data
     */
    private static function incompleteness(array $data): ?string {
        if (is_string($data['incompleteSince'] ?? null)) {
            return $data['incompleteSince'];
        }
        if (array_key_exists('hitMatrix', $data) || (int) ($data['hits'] ?? 0) === 0) {
            return null;
        }
        return is_string($data['updatedAt'] ?? null) ? $data['updatedAt'] : null;
    }

    /**
     * The powers after a `power` event of the agent. A pack has one power: a new one replaces the old, whose "off" then
     * ends nothing. An "on" older than the current one only counts as picked up. A pickup whose power the agent could not
     * tell (`unknown`) comes late, with the time of the pickup, and any "off" ends it. A team's pickup the agent marks
     * `unconfirmed` waits for the pack's "off" or lives: the console counts nothing to a pack out of the pod's reach.
     *
     * @param array<int, array{type: string, at: string, off: string|null, count: int, pod: int|null, stray: bool}> $powers
     * @param array<int, array{type: string, at: string, pod: int|null, stray: bool}> $unconfirmed
     * @param list<array{seq: int, at: string, vest: int, type: string, pod: int|null, unconfirmed: bool}> $pickups
     *
     * @return array{array<int, array{type: string, at: string, off: string|null, count: int, pod: int|null, stray: bool}>, array<int, array{type: string, at: string, pod: int|null, stray: bool}>, list<array{seq: int, at: string, vest: int, type: string, pod: int|null, unconfirmed: bool}>}
     */
    private static function powered(array $powers, array $unconfirmed, array $pickups, LiveEvent $event): array {
        $data = $event->data;
        $vest = $data['vest'] ?? null;
        $type = is_string($data['power'] ?? null) ? mb_substr(mb_strtolower(trim($data['power'])), 0, 40) : '';
        // The console's local time, as the hits have it: the agent adds its zone to a power.
        $at = is_string($data['at'] ?? null) ? substr($data['at'], 0, 19) : '';
        $on = $data['on'] ?? null;
        if ( ! is_int($vest) || $type === '' || $at === '' || ! is_bool($on)) {
            return [$powers, $unconfirmed, $pickups];
        }
        if ($on) {
            $new = [
                'type'  => $type,
                'at'    => $at,
                'pod'   => is_int($data['pod'] ?? null) ? $data['pod'] : null,
                // No hit on the pod was reported: it is off and gave by settings its profile no longer says.
                'stray' => ($data['stray'] ?? null) === true,
            ];
            $doubt = ($data['unconfirmed'] ?? null) === true;
            $pickups[] = ['seq' => $event->seq, 'at' => $at, 'vest' => $vest, 'type' => $type, 'pod' => $new['pod'], 'unconfirmed' => $doubt];
            $pickups = array_slice($pickups, -self::MAX_PICKUPS_KEPT);
            if ($doubt) {
                if ($at >= ($unconfirmed[$vest]['at'] ?? '')) {
                    $unconfirmed[$vest] = $new;
                }
            } else {
                $powers = self::taken($powers, $vest, $new);
                // What the pack shows from now on is of this pickup: an older doubt stays one.
                if (($unconfirmed[$vest]['at'] ?? '~') <= $at) {
                    unset($unconfirmed[$vest]);
                }
            }
            return [$powers, $unconfirmed, $pickups];
        }
        $doubted = $unconfirmed[$vest]['type'] ?? null;
        if ($doubted === $type || $doubted === 'unknown') {
            [$powers, $unconfirmed] = self::confirmed($powers, $unconfirmed, $vest, $at);
        }
        $power = $powers[$vest] ?? null;
        if ($power !== null && ($power['type'] === $type || $power['type'] === 'unknown') && $at >= $power['at']) {
            $powers[$vest] = ['off' => $at] + $power;
        }
        return [$powers, $unconfirmed, $pickups];
    }

    /**
     * The pickup a pack was not known to have got counts, with its own time, once: the pack showed at `$at` that the pod
     * reaches it.
     *
     * @param array<int, array{type: string, at: string, off: string|null, count: int, pod: int|null, stray: bool}> $powers
     * @param array<int, array{type: string, at: string, pod: int|null, stray: bool}> $unconfirmed
     *
     * @return array{array<int, array{type: string, at: string, off: string|null, count: int, pod: int|null, stray: bool}>, array<int, array{type: string, at: string, pod: int|null, stray: bool}>}
     */
    private static function confirmed(array $powers, array $unconfirmed, int $vest, string $at): array {
        $pickup = $unconfirmed[$vest] ?? null;
        if ($pickup !== null && $at >= $pickup['at']) {
            $powers = self::taken($powers, $vest, $pickup);
            unset($unconfirmed[$vest]);
        }
        return [$powers, $unconfirmed];
    }

    /**
     * One more pickup of the pack; the newest is the power it has.
     *
     * @param array<int, array{type: string, at: string, off: string|null, count: int, pod: int|null, stray: bool}> $powers
     * @param array{type: string, at: string, pod: int|null, stray: bool} $pickup
     *
     * @return array<int, array{type: string, at: string, off: string|null, count: int, pod: int|null, stray: bool}>
     */
    private static function taken(array $powers, int $vest, array $pickup): array {
        $power = $powers[$vest] ?? null;
        $count = ($power['count'] ?? 0) + 1;
        $powers[$vest] = $power === null || $pickup['at'] >= $power['at']
            ? ['off' => null, 'count' => $count] + $pickup
            : ['count' => $count] + $power;
        return $powers;
    }

    /**
     * @return array<int, array{type: string, at: string, pod: int|null, stray: bool}>
     */
    private static function storedUnconfirmed(mixed $data): array {
        $pickups = [];
        foreach (is_array($data) ? $data : [] as $vest => $one) {
            if (is_array($one) && is_string($one['type'] ?? null) && is_string($one['at'] ?? null)) {
                $pickups[(int) $vest] = [
                    'type'  => $one['type'],
                    'at'    => $one['at'],
                    'pod'   => is_int($one['pod'] ?? null) ? $one['pod'] : null,
                    'stray' => ($one['stray'] ?? null) === true,
                ];
            }
        }
        return $pickups;
    }

    /**
     * @return list<array{seq: int, at: string, vest: int, type: string, pod: int|null, unconfirmed: bool}>
     */
    private static function storedPickups(mixed $data): array {
        $pickups = [];
        foreach (is_array($data) ? $data : [] as $one) {
            if (is_array($one) && is_string($one['type'] ?? null) && is_string($one['at'] ?? null)) {
                $pickups[] = [
                    'seq'         => (int) ($one['seq'] ?? 0),
                    'at'          => $one['at'],
                    'vest'        => (int) ($one['vest'] ?? 0),
                    'type'        => $one['type'],
                    'pod'         => is_int($one['pod'] ?? null) ? $one['pod'] : null,
                    'unconfirmed' => ($one['unconfirmed'] ?? null) === true,
                ];
            }
        }
        return $pickups;
    }

    /**
     * @return array<int, array{type: string, at: string, off: string|null, count: int, pod: int|null, stray: bool}>
     */
    private static function powers(mixed $data): array {
        $powers = [];
        foreach (is_array($data) ? $data : [] as $vest => $power) {
            if (is_array($power) && is_string($power['type'] ?? null) && is_string($power['at'] ?? null)) {
                $powers[(int) $vest] = [
                    'type'  => $power['type'],
                    'at'    => $power['at'],
                    'off'   => is_string($power['off'] ?? null) ? $power['off'] : null,
                    'count' => (int) ($power['count'] ?? 1),
                    'pod'   => is_int($power['pod'] ?? null) ? $power['pod'] : null,
                    'stray' => ($power['stray'] ?? null) === true,
                ];
            }
        }
        return $powers;
    }

    /**
     * The lives a minipod took from a team or a pack (a hit base). The pack's own report of its count (`left`) tells of
     * no amount and is not kept.
     *
     * @param list<array{seq: int, at: string, team: int|null, vest: int|null, taken: int|null}> $lives
     *
     * @return list<array{seq: int, at: string, team: int|null, vest: int|null, taken: int|null}> The last of them
     */
    private static function livesTaken(array $lives, LiveEvent $event): array {
        $data = $event->data;
        $team = is_int($data['team'] ?? null) ? $data['team'] : null;
        $vest = is_int($data['vest'] ?? null) ? $data['vest'] : null;
        $at = is_string($data['at'] ?? null) ? substr($data['at'], 0, 19) : '';
        if (($team === null && $vest === null) || isset($data['left']) || $at === '') {
            return $lives;
        }
        $lives[] = [
            'seq'   => $event->seq,
            'at'    => $at,
            'team'  => $team,
            'vest'  => $vest,
            'taken' => is_int($data['taken'] ?? null) ? $data['taken'] : null,
        ];
        return array_slice($lives, -self::MAX_LIVES_KEPT);
    }

    /**
     * @return list<array{seq: int, at: string, team: int|null, vest: int|null, taken: int|null}>
     */
    private static function storedLives(mixed $data): array {
        $lives = [];
        foreach (is_array($data) ? $data : [] as $one) {
            if (is_array($one) && is_string($one['at'] ?? null)) {
                $lives[] = [
                    'seq'   => (int) ($one['seq'] ?? 0),
                    'at'    => $one['at'],
                    'team'  => is_int($one['team'] ?? null) ? $one['team'] : null,
                    'vest'  => is_int($one['vest'] ?? null) ? $one['vest'] : null,
                    'taken' => is_int($one['taken'] ?? null) ? $one['taken'] : null,
                ];
            }
        }
        return $lives;
    }

    /**
     * How long the timed powers of the minipods of the game last, as their profiles on the console say (a `pods` event,
     * once per game). A shield has no time.
     *
     * @param array<string, mixed> $data The event, or what {@see toArray()} gave back from the store
     *
     * @return array<int, array<string, int>> Seconds by the unit of the pod and the power
     */
    private static function podDurations(array $data): array {
        $pods = [];
        foreach (is_array($data['pods'] ?? null) ? $data['pods'] : [] as $pod) {
            if ( ! is_array($pod) || ! is_int($pod['unit'] ?? null) || ! is_array($pod['powers'] ?? null)) {
                continue;
            }
            foreach ($pod['powers'] as $power) {
                $type = is_array($power) && is_string($power['power'] ?? null) ? mb_strtolower(trim($power['power'])) : '';
                $seconds = is_array($power) ? $power['seconds'] ?? null : null;
                if ($type !== '' && is_int($seconds) && $seconds > 0 && $seconds <= 600) {
                    $pods[$pod['unit']][mb_substr($type, 0, 40)] = $seconds;
                }
            }
        }
        return $pods;
    }

    /**
     * @return array<int, array<string, int>>
     */
    private static function storedPods(mixed $data): array {
        $pods = [];
        foreach (is_array($data) ? $data : [] as $unit => $powers) {
            $pods[(int) $unit] = array_map(intval(...), is_array($powers) ? $powers : []);
        }
        return $pods;
    }

    /**
     * @return array<int, array{int, int}>
     */
    private static function streaks(mixed $data): array {
        $streaks = [];
        foreach (is_array($data) ? $data : [] as $vest => $streak) {
            $streaks[(int) $vest] = [(int) ($streak[0] ?? 0), (int) ($streak[1] ?? 0)];
        }
        return $streaks;
    }

    /**
     * @return array<int, array<int, int>>
     */
    private static function matrix(mixed $data): array {
        if ( ! is_array($data)) {
            return [];
        }
        $matrix = [];
        foreach ($data as $shooter => $targets) {
            foreach ((array) $targets as $target => $count) {
                $matrix[(int) $shooter][(int) $target] = (int) $count;
            }
        }
        return $matrix;
    }
}
