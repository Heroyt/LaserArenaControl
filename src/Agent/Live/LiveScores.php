<?php

declare(strict_types=1);

namespace App\Agent\Live;

use DateTimeImmutable;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\GameType;
use Lsr\LgDomain\Game\Player;
use Lsr\LgDomain\Game\Settings\Evo6Settings;
use Lsr\LgDomain\Game\Settings\ScoringRules;
use Lsr\LgDomain\Game\Stats\Evo6PlayerStats;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Game\Team;
use Lsr\LgDomain\Rule\RuleRegistry;
use Lsr\LgDomain\Rule\RuleSet;
use Lsr\LgDomain\Score\ScoreCalculator;

/**
 * The hit counters and the score of a running game, from the hits of the live feed and the rules of the game. The score
 * is computed by the same {@see ScoreCalculator} as a recalculated result, i.e. the console's formula; only hits are
 * known live, so it is approximate: the bus does not carry every hit (about 9 in 10 arrive), no shots or
 * penalties, and a power only when the console's log says it.
 */
final class LiveScores
{
    /**
     * The console numbers its mines (minipods, up to 8) from here on, the vests stand below: unit 53 is `MINESTYLE` 0
     * of the result file. A mine is hit and hits like a vest, but it is no player and has no line in the game file.
     */
    public const int FIRST_MINE = 53;

    public static function isMine(int $unit): bool {
        return $unit >= self::FIRST_MINE;
    }

    /**
     * Hits and deaths of every vest of the hit matrix, split into opponents and teammates when the rules say the teams.
     * A hit on a mine is nobody's; a mine that hits a player is a death of neither an opponent nor a teammate.
     *
     * @param array<int, array<int, int>> $matrix Hits by shooter and target vest
     * @return array<int, array{hits: int, deaths: int, hitsOwn: int, hitsOther: int, deathsOwn: int, deathsOther: int, mines: int}>
     */
    public static function counts(array $matrix, ?LiveRules $rules): array {
        $empty = ['hits' => 0, 'deaths' => 0, 'hitsOwn' => 0, 'hitsOther' => 0, 'deathsOwn' => 0, 'deathsOther' => 0, 'mines' => 0];
        $counts = [];
        foreach ($matrix as $shooter => $targets) {
            foreach ($targets as $target => $count) {
                if (self::isMine($target)) {
                    continue;
                }
                if (self::isMine($shooter)) {
                    $of = $counts[$target] ?? $empty;
                    $of['deaths'] += $count;
                    $of['mines'] += $count;
                    $counts[$target] = $of;
                    continue;
                }
                $own = $rules !== null && ! $rules->solo
                    && isset($rules->players[$shooter], $rules->players[$target])
                    && $rules->players[$shooter]['team'] === $rules->players[$target]['team'];
                $by = $counts[$shooter] ?? $empty;
                $by['hits'] += $count;
                $by['hitsOwn'] += $own ? $count : 0;
                $by['hitsOther'] += $own ? 0 : $count;
                $counts[$shooter] = $by;
                $of = $counts[$target] ?? $empty;
                $of['deaths'] += $count;
                $of['deathsOwn'] += $own ? $count : 0;
                $of['deathsOther'] += $own ? 0 : $count;
                $counts[$target] = $of;
            }
        }
        return $counts;
    }

    /**
     * @param array<int, array<int, int>> $matrix Hits by shooter and target vest
     * @param array<int, int> $pickups How many powers each vest has picked up
     * @return array{players: array<int, int>, teams: array<int, int>}|null Score by vest and by team number (no teams in
     *         a solo game), or null when the game's score cannot be computed
     */
    public static function scores(LiveRules $rules, array $matrix, array $pickups = []): ?array {
        if ($rules->unsupported !== null) {
            return null;
        }
        $counts = self::counts($matrix, $rules);
        // A vest the game does not have: the rules are not the rules of this game.
        if (array_diff_key($counts, $rules->players) !== []) {
            return null;
        }

        $game = new Game(
            System::Evo6,
            'live',
            new DateTimeImmutable('@0'),
            $rules->solo ? GameType::Solo : GameType::Team,
            settings: new Evo6Settings(
                new ScoringRules($rules->hitOther, $rules->hitOwn, $rules->deathOther, $rules->deathOwn, hitPod: $rules->hitByMine, shot: 0),
                power: $rules->powerPoints,
            ),
        );
        /** @var array<int, Team> $teams */
        $teams = [];
        /** @var array<int, Player> $players */
        $players = [];
        foreach ($rules->players as $vest => $info) {
            $team = null;
            if ( ! $rules->solo) {
                if ( ! isset($teams[$info['team']])) {
                    $teams[$info['team']] = new Team($info['team']);
                    $game->addTeam($teams[$info['team']]);
                }
                $team = $teams[$info['team']];
            }
            $count = $counts[$vest] ?? null;
            $players[$vest] = new Player(
                System::Evo6,
                $vest,
                hits       : $count['hits'] ?? 0,
                // As in a result file: a kill by a minipod is counted in `minesHits` alone, not among the deaths.
                deaths     : ($count['deaths'] ?? 0) - ($count['mines'] ?? 0),
                hitsOther  : $count['hitsOther'] ?? 0,
                hitsOwn    : $count['hitsOwn'] ?? 0,
                deathsOther: $count['deathsOther'] ?? 0,
                deathsOwn  : $count['deathsOwn'] ?? 0,
                stats      : new Evo6PlayerStats(bonuses: $pickups[$vest] ?? 0, minesHits: $count['mines'] ?? 0),
            );
            $game->addPlayer($players[$vest], $team);
        }

        if ( ! new ScoreCalculator()->recalculate($game, RuleSet::fromBindings(new RuleRegistry(), []))) {
            return null;
        }

        return [
            'players' => array_map(static fn (Player $player): int => $player->score, $players),
            'teams'   => array_map(static fn (Team $team): int => $team->score, $teams),
        ];
    }
}
