<?php

declare(strict_types=1);

namespace App\Game\Application\LegacyFormat;

use App\Game\Application\Query\StoredGame;
use App\Game\Infrastructure\LacRegressionModels;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\GameModes\AbstractMode;
use App\GameModels\Tools\Lasermaxx\RegressionStatCalculator;
use App\Services\RegressionCalculator;
use Lsr\Helpers\Tools\Strings;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\Lg\Results\LaserMaxx\AccuracyBonus;
use Lsr\Lg\Results\LaserMaxx\Evo6\EncouragementBonus;
use Lsr\Lg\Results\LaserMaxx\Evo6\HitType;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\GameType;
use Lsr\LgDomain\Game\Settings\Evo5Settings;
use Lsr\LgDomain\Game\Settings\Evo6Settings;
use Lsr\LgDomain\Game\Settings\ScoringRules;
use Lsr\LgDomain\Game\Settings\SwitchRules;
use Lsr\LgDomain\Game\Settings\VipRules;
use Lsr\LgDomain\Game\Settings\ZombieRules;
use Lsr\LgDomain\Game\Stats\Evo5PlayerStats;
use Lsr\LgDomain\Game\Stats\Evo6PlayerStats;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Skill\RegressionTarget;

/**
 * One game as the legacy models turned it into JSON: the same keys in the same order, with the same values, faults
 * included. LaserLiga's v1 API, LAC's own API and the stored live games read this format.
 *
 * Players with the same name in the same team were one "linked player" to the legacy game; that entry holds only what
 * the legacy object happened to have set (no name, no hit or shot counts) beside the players it stands for.
 */
final class LegacyGameJson
{
    private const string EVO6_PLAYER = 'App\\GameModels\\Game\\Lasermaxx\\Evo6\\Player';
    private const string EVO6_TEAM = 'App\\GameModels\\Game\\Lasermaxx\\Evo6\\Team';
    private const string EVO5_PLAYER = 'App\\GameModels\\Game\\Lasermaxx\\Evo5\\Player';

    /** @var array<string,list<float>|null> Regression models by target, type and mode, asked for once */
    private array $models = [];

    /** @var array<string,array{0:AbstractMode,1:array<string,mixed>}> Modes and their JSON by system, number and name */
    private array $modes = [];

    public function __construct(private readonly RegressionStatCalculator $regression) {
    }

    /**
     * @param bool $linkPlayers Whether players of one name and team are one entry, as in a game loaded from the
     *                          database; false lists every vest, as in a game just imported
     * @param list<int> $assigned Vests of the entries that got their account for this very message
     *
     * @return array<string,mixed> Ready for the serializer: dates and LAC's models are objects
     */
    public function build(StoredGame $stored, LegacyContext $context, bool $linkPlayers = true, array $assigned = []): array {
        $game = $stored->game;
        $system = $game->system;
        $type = self::gameType($game);
        [$mode, $modeJson] = $this->modes[$system->value . '/' . $stored->modeNumber . '/' . $game->modeName] ??= $this->modeWithJson($stored);
        $roster = LegacyRoster::of($game, $context->legacyIds);
        $settings = $game->settings;

        $players = $this->players($game, $roster, $context, $mode, $type, $linkPlayers, $assigned);
        $teams = [];
        foreach ($roster->teams as $colour => $team) {
            $teams[$colour] = $this->team($game, $team, $context);
        }

        $data = [];
        if ($system === System::Evo6) {
            $data['playerClass'] = self::EVO6_PLAYER;
            $data['teamClass'] = self::EVO6_TEAM;
        }
        $switch = $settings instanceof Evo5Settings || $settings instanceof Evo6Settings ? $settings->switch : new SwitchRules();
        $blastShots = ($settings instanceof Evo5Settings || $settings instanceof Evo6Settings) && $settings->blastShots;
        $scoring = $settings instanceof Evo5Settings || $settings instanceof Evo6Settings ? $settings->scoring : new ScoringRules();
        if ($system === System::Evo6) {
            $evo6 = $settings instanceof Evo6Settings ? $settings : new Evo6Settings();
            $data['blastShots'] = $blastShots;
            $data['scoring'] = self::scoring($scoring) + [
                'encouragementBonus'      => (EncouragementBonus::tryFrom($evo6->encouragementBonus ?? 0) ?? EncouragementBonus::OFF)->value,
                'encouragementBonusScore' => $evo6->encouragementBonusScore ?? 0,
                'power'                   => $evo6->power ?? 0,
                'penalty'                 => $evo6->penalty ?? 0,
                'activity'                => $evo6->activity ?? 0,
                'knockout'                => $evo6->knockout ?? 0,
            ];
            $data['triggerSpeed'] = $evo6->triggerSpeed;
            $data['gameStyleType'] = $evo6->gameStyleType;
            $data['hitGainSettings'] = ['ammo' => $evo6->hitGainAmmo, 'lives' => $evo6->hitGainLives];
            $data['respawnSettings'] = ['respawnLives' => $evo6->respawnLives];
        } else {
            $data['scoring'] = self::scoring($scoring);
        }
        // A column that was null left the legacy property out, or on its default
        if ($game->fileNumber !== null) {
            $data['fileNumber'] = $game->fileNumber;
        }
        $data['lives'] = $game->lives ?? 9999;
        $data['ammo'] = $game->ammo ?? 9999;
        $data['respawn'] = $game->respawn ?? 5;
        $data['reloadClips'] = $settings instanceof Evo5Settings || $settings instanceof Evo6Settings ? $settings->reloadClips : 0;
        $data['allowFriendlyFire'] = $game->allowFriendlyFire ?? true;
        $data['antiStalking'] = ($settings instanceof Evo5Settings || $settings instanceof Evo6Settings) && $settings->antiStalking;
        if ($system !== System::Evo6) {
            $data['blastShots'] = $blastShots;
        }
        $data['switchOn'] = $switch->on;
        $data['switchLives'] = $switch->lives;
        $data['zombieSettings'] = self::zombie($settings instanceof Evo5Settings || $settings instanceof Evo6Settings ? $settings->zombie : new ZombieRules());
        $data['vipSettings'] = self::vip($settings instanceof Evo5Settings || $settings instanceof Evo6Settings ? $settings->vip : new VipRules());
        $data['playEnd'] = null;
        $data['realEnd'] = null;
        $data['resultsFile'] = $game->resultsFile;
        if ($game->modeName !== null) {
            $data['modeName'] = $game->modeName;
        }
        $data['fileTime'] = $game->fileTime;
        $data['start'] = $game->start;
        $data['importTime'] = $game->importTime;
        $data['end'] = $game->end;
        $data['timing'] = [
            'before'     => $game->timing->before ?? 0,
            'gameLength' => $game->timing->gameLength ?? 0,
            'after'      => $game->timing->after ?? 0,
        ];
        $data['code'] = $game->code;
        $modeJson['variations'] = $game->meta['variations'] ?? [];
        $data['mode'] = $modeJson;
        $data['gameType'] = $type->value;
        $data['sync'] = $game->syncedAt !== null;
        $data['music'] = $game->musicId === null ? null : $context->music[$game->musicId] ?? null;
        $group = $game->groupId === null ? null : $context->groups[$game->groupId] ?? null;
        $data['group'] = $group === null ? null : ['id' => $group->id, 'name' => $group->name, 'active' => $group->active];
        // Saving a player who just got an account computed its missing relative values, which counted the players: the
        // legacy JSON then had the count here
        if ($assigned !== [] && self::savedUncounted($roster, $mode, $assigned)) {
            $data['playerCount'] = count($players);
        }
        $data['players'] = $players;
        $data['teams'] = $teams;
        $data['id'] = $roster->gameId;
        $data['playerCount'] = count($players);
        $data['teamCount'] = count($teams);
        $data['system'] = $system->value;
        $meta = $game->meta;
        unset($meta['legacy']);
        $data['metaData'] = $meta;
        $table = $context->tables[$game->code] ?? null;
        if ($table !== null) {
            $data['table'] = $table;
        }
        $match = $context->tournamentGames[$game->code] ?? null;
        $data['tournamentGame'] = $match?->id;
        $data['tournament'] = $match?->tournament->id;

        return $data;
    }

    /**
     * Which vests each entry of the legacy game's players stands for: players of one name in one team were one.
     *
     * @return array<int,non-empty-list<int>> By the entry's vest (the first of them)
     */
    public function entries(StoredGame $stored): array {
        $mode = $this->mode($stored);
        $roster = LegacyRoster::of($stored->game, ['game' => [], 'team' => [], 'player' => []]);
        $entries = [];
        foreach (self::link($roster->players, $mode) as $group) {
            $entries[$group[0]->player->vest] = array_map(static fn (LegacyPlayer $player): int => $player->player->vest, $group);
        }

        return $entries;
    }

    /**
     * Whether a player of an entry that just got an account had no relative values.
     *
     * @param list<int> $assigned
     */
    private static function savedUncounted(LegacyRoster $roster, AbstractMode $mode, array $assigned): bool {
        foreach (self::link($roster->players, $mode) as $group) {
            if ( ! in_array($group[0]->player->vest, $assigned, true)) {
                continue;
            }
            foreach ($group as $player) {
                $stats = $player->player->stats;
                if (($stats instanceof Evo5PlayerStats || $stats instanceof Evo6PlayerStats)
                    && ($stats->relativeHits === null || $stats->relativeDeaths === null)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array{0:AbstractMode,1:array<string,mixed>} */
    private function modeWithJson(StoredGame $stored): array {
        $mode = $this->mode($stored);

        return [$mode, $mode->jsonSerialize()];
    }

    /**
     * The mode the legacy model had: the stored number, else one found by the name. The legacy model looked for it before
     * it had read the game's type, so it searched among the team modes for solo games too.
     */
    private function mode(StoredGame $stored): AbstractMode {
        $system = $stored->game->system->value;
        if ($stored->modeNumber !== null) {
            $mode = GameModeFactory::getById($stored->modeNumber, ['system' => $system]);
            if ($mode !== null) {
                return $mode;
            }
        }

        return $stored->game->modeName !== null
            ? GameModeFactory::find($stored->game->modeName, GameModeType::TEAM, $system)
            : GameModeFactory::findModeObject($system, null, GameModeType::TEAM);
    }

    /** The type the legacy game had: the migration makes a team game nobody played in a team solo (D-149). */
    private static function gameType(Game $game): GameType {
        $legacy = $game->meta['legacy'] ?? null;
        $type = is_array($legacy) && is_string($legacy['gameType'] ?? null) ? GameType::tryFrom($legacy['gameType']) : null;

        return $type ?? $game->type;
    }

    /**
     * Players of one name in one team, as `WithLinkedPlayers` grouped them.
     *
     * @param list<LegacyPlayer> $players
     *
     * @return list<non-empty-list<LegacyPlayer>> The single ones in their order, then the linked ones
     */
    private static function link(array $players, AbstractMode $mode): array {
        $byName = [];
        foreach ($players as $player) {
            $byName[$player->player->name . '_' . self::colour($player, $mode)][] = $player;
        }
        $single = $linked = [];
        foreach ($players as $player) {
            if (count($byName[$player->player->name . '_' . self::colour($player, $mode)]) === 1) {
                $single[] = [$player];
            }
        }
        foreach ($byName as $group) {
            if (count($group) > 1) {
                $linked[] = $group;
            }
        }

        return [...$single, ...$linked];
    }

    private static function colour(LegacyPlayer $player, AbstractMode $mode): int {
        return $player->team->color ?? ($mode->isSolo() ? 2 : 0);
    }

    /**
     * @param list<int> $assigned
     *
     * @return array<int,array<string,mixed>> By vest
     */
    private function players(
        Game          $game,
        LegacyRoster  $roster,
        LegacyContext $context,
        AbstractMode $mode,
        GameType      $type,
        bool          $linkPlayers,
        array         $assigned,
    ): array {
        $entries = $linkPlayers ? self::link($roster->players, $mode) : array_map(static fn (LegacyPlayer $player): array => [$player], $roster->players);
        $count = count($entries);
        $linked = $count < count($roster->players);
        $byVest = [];
        foreach ($roster->players as $player) {
            $byVest[$player->player->vest] = $player;
        }

        $positions = [];
        if ($linked) {
            // The legacy game ranked the entries again once it had linked some
            $scores = array_map(
                static fn (array $group): int => array_sum(array_map(static fn (LegacyPlayer $p): int => $p->player->score, $group)),
                $entries,
            );
            arsort($scores);
            $position = 1;
            foreach (array_keys($scores) as $entry) {
                $positions[$entry] = $position++;
            }
        }

        $hits = $this->hits($entries, $byVest);

        $players = [];
        foreach ($entries as $index => $group) {
            $vest = $group[0]->player->vest;
            $position = $positions[$index] ?? $group[0]->player->position;
            if (count($group) === 1) {
                $players[$vest] = $this->player($game, $group[0], $context, $mode, $type, $count, $position, $hits[$index]);
                continue;
            }
            $players[$vest] = $this->linkedPlayer($game, $group, $context, $mode, $type, $count, $position, $hits[$index], in_array($vest, $assigned, true), $byVest);
        }

        return $players;
    }

    /**
     * The hit matrix rows of the entries. A linked entry adds the rows of its players up, and every entry then counts the
     * hits on one vest of a linked player onto its other vests, one after the other (so later vests count some twice).
     *
     * @param list<non-empty-list<LegacyPlayer>> $entries
     * @param array<int,LegacyPlayer> $byVest
     *
     * @return list<array<int,array{shot:int,shotVest:int,target:int,targetVest:int,count:int}>> By entry, then target vest
     */
    private function hits(array $entries, array $byVest): array {
        $hits = [];
        $linkedVests = [];
        foreach ($entries as $group) {
            $row = [];
            foreach ($group as $player) {
                foreach (self::hitsOf($player, $byVest) as $vest => $hit) {
                    if (isset($row[$vest])) {
                        $row[$vest]['count'] += $hit['count'];
                        continue;
                    }
                    $row[$vest] = ['shot' => $group[0]->id, 'shotVest' => $group[0]->player->vest] + $hit;
                }
            }
            $hits[] = $row;
            if (count($group) > 1) {
                $vests = array_map(static fn (LegacyPlayer $player): int => $player->player->vest, $group);
                foreach ($vests as $vest) {
                    $linkedVests[$vest] = $vests;
                }
            }
        }
        if ($linkedVests === []) {
            return $hits;
        }
        foreach ($hits as &$row) {
            foreach (array_keys($row) as $vest) {
                foreach ($linkedVests[$vest] ?? [] as $linked) {
                    if ($linked !== $vest) {
                        $row[$vest]['count'] += $row[$linked]['count'] ?? 0;
                    }
                }
            }
        }
        unset($row);

        return $hits;
    }

    /**
     * @param array<int,LegacyPlayer> $byVest
     *
     * @return array<int,array{shot:int,shotVest:int,target:int,targetVest:int,count:int}> By target vest, in the order of
     *                                                                                 the targets' ids
     */
    private static function hitsOf(LegacyPlayer $player, array $byVest): array {
        $hits = [];
        foreach ($player->player->hitsOnPlayers() as $hit) {
            $target = $byVest[$hit->target->vest];
            $hits[$target->id] = [
                'shot'       => $player->id,
                'shotVest'   => $player->player->vest,
                'target'     => $target->id,
                'targetVest' => $target->player->vest,
                'count'      => $hit->count,
            ];
        }
        ksort($hits);
        $byTarget = [];
        foreach ($hits as $hit) {
            $byTarget[$hit['targetVest']] = $hit;
        }

        return $byTarget;
    }

    /**
     * @param array<int,array{shot:int,shotVest:int,target:int,targetVest:int,count:int}> $hits
     *
     * @return array<string,mixed>
     */
    private function player(
        Game          $game,
        LegacyPlayer  $legacy,
        LegacyContext $context,
        AbstractMode $mode,
        GameType      $type,
        int           $playerCount,
        int           $position,
        array         $hits,
    ): array {
        $player = $legacy->player;
        $stats = $player->stats;
        $data = [];
        if ($game->system === System::Evo6) {
            $stats = $stats instanceof Evo6PlayerStats ? $stats : new Evo6PlayerStats();
            $lives = $game->lives ?? 9999;
            $respawnLives = $game->settings instanceof Evo6Settings ? $game->settings->respawnLives : 0;
            $data['bonuses'] = $stats->bonuses;
            $data['activity'] = $stats->activity;
            $data['calories'] = $stats->calories;
            $data['scoreActivity'] = $stats->scoreActivity;
            $data['scoreEncouragement'] = $stats->scoreEncouragement;
            $data['scoreKnockout'] = $stats->scoreKnockout;
            $data['scorePenalty'] = $stats->scorePenalty;
            $data['scoreReality'] = $stats->scoreReality;
            $data['penaltyCount'] = $stats->penaltyCount;
            $data['birthday'] = $stats->birthday;
            $data['respawns'] = $player->deaths < $lives ? 0 : (int) floor(($player->deaths - $lives) / $respawnLives);
        } else {
            $stats = $stats instanceof Evo5PlayerStats ? $stats : new Evo5PlayerStats();
            $bonus = $stats->bonus;
            $data['bonus'] = [
                'array'        => [
                    'agent'        => $bonus->agent,
                    'invisibility' => $bonus->invisibility,
                    'machine_gun'  => $bonus->machineGun,
                    'shield'       => $bonus->shield,
                ],
                'sum'          => $bonus->sum(),
                'agent'        => $bonus->agent,
                'invisibility' => $bonus->invisibility,
                'machineGun'   => $bonus->machineGun,
                'shield'       => $bonus->shield,
            ];
        }
        $data['game'] = $game->code;
        $data['team'] = $legacy->team === null ? null : $this->team($game, $legacy->team, $context);
        $data['shotPoints'] = $stats->shotPoints;
        $data['scoreBonus'] = $stats->scoreBonus;
        $data['scorePowers'] = $stats->scorePowers;
        $data['scoreMines'] = $stats->scoreMines;
        $data['scoreAccuracy'] = $stats->scoreAccuracy;
        $data['ammoRest'] = $stats->ammoRest;
        $data['livesRest'] = $stats->livesRest ?? 0;
        $data['minesHits'] = $stats->minesHits;
        $data['hitsOther'] = $player->hitsOther;
        $data['hitsOwn'] = $player->hitsOwn;
        $data['deathsOwn'] = $player->deathsOwn;
        $data['deathsOther'] = $player->deathsOther;
        $data['vip'] = $stats->vip;
        $data['scoreVip'] = $stats->scoreVip;
        $data['myLasermaxx'] = $stats->myLasermaxx;
        $data['name'] = $player->name;
        $data['score'] = $player->score;
        $data['skill'] = $player->skill;
        $data['vest'] = $player->vest;
        $data['shots'] = $player->shots;
        $data['accuracy'] = $player->accuracy;
        $data['hits'] = $player->hits;
        $data['deaths'] = $player->deaths;
        $data['position'] = $position;
        $data['hitPlayers'] = $hits;
        $user = $player->userId === null ? null : $context->users[$player->userId] ?? null;
        $data['user'] = $user?->id;
        $data['color'] = self::colour($legacy, $mode);
        $data['miss'] = $player->shots - $player->hits;
        $relative = fn (RegressionTarget $target, int $value): ?float => $this->relative(
            $target,
            $value,
            $game,
            $mode,
            $type,
            $legacy->team,
            $playerCount,
        );
        $data['relativeHits'] = $stats->relativeHits ?? $relative(RegressionTarget::Hits, $player->hits);
        $data['relativeDeaths'] = $stats->relativeDeaths ?? $relative(RegressionTarget::Deaths, $player->deaths);
        $data['id'] = $legacy->id;
        if ($user !== null) {
            $data['code'] = $user->getCode();
            $data['rank'] = $user->rank;
        }
        $data['avgSkill'] = $this->skill($game, $context, $player->name, $player->skill);
        if ($player->tournamentPlayerId !== null && isset($context->tournamentPlayers[$player->tournamentPlayerId])) {
            $data['tournamentPlayer'] = $context->tournamentPlayers[$player->tournamentPlayerId]->idPublic;
        }

        return $data;
    }

    /**
     * @param non-empty-list<LegacyPlayer> $group
     * @param array<int,array{shot:int,shotVest:int,target:int,targetVest:int,count:int}> $hits
     * @param array<int,LegacyPlayer> $byVest
     *
     * @return array<string,mixed>
     */
    private function linkedPlayer(
        Game          $game,
        array         $group,
        LegacyContext $context,
        AbstractMode $mode,
        GameType      $type,
        int           $playerCount,
        int           $position,
        array         $hits,
        bool          $assigned,
        array         $byVest,
    ): array {
        $first = $group[0];
        $sum = static fn (string $property): int => array_sum(array_map(static fn (LegacyPlayer $p): int => $p->player->{$property}, $group));
        $score = $sum('score');
        $totalHits = $sum('hits');
        $shots = $sum('shots');
        $deaths = $sum('deaths');
        $user = $first->player->userId === null ? null : $context->users[$first->player->userId] ?? null;

        $data = ['id' => $first->id];
        // The legacy game read the score only to rank the entries, which one entry alone does not need
        if ($playerCount > 1) {
            $data['score'] = $score;
        }
        $data['vest'] = $first->player->vest;
        if ($assigned) {
            $data['user'] = $user?->id;
        }
        $players = [];
        foreach ($group as $member) {
            $players[] = $this->player($game, $member, $context, $mode, $type, $playerCount, $member->player->position, self::hitsOf($member, $byVest));
        }
        $data['players'] = $players;
        $data['vests'] = array_map(static fn (LegacyPlayer $p): int => $p->player->vest, $group);
        if ($game->system === System::Evo6) {
            $data['calories'] = 0;
        }
        $data['scoreBonus'] = 0;
        $data['livesRest'] = 0;
        $data['skill'] = 0;
        $data['position'] = $position;
        $data['hitPlayers'] = $hits;
        $data['color'] = self::colour($first, $mode);
        $data['miss'] = $shots - $totalHits;
        $data['relativeHits'] = $this->relative(RegressionTarget::Hits, $totalHits, $game, $mode, $type, $first->team, $playerCount);
        $data['relativeDeaths'] = $this->relative(RegressionTarget::Deaths, $deaths, $game, $mode, $type, $first->team, $playerCount);
        $data['user'] = $user?->id;
        if ($user !== null) {
            $data['code'] = $user->getCode();
            $data['rank'] = $user->rank;
        }
        $data['avgSkill'] = $this->skill($game, $context, $first->player->name, 0);

        return $data;
    }

    /** @return array<string,mixed> */
    private function team(Game $game, LegacyTeam $team, LegacyContext $context): array {
        $data = [
            'playerClass' => $game->system === System::Evo6 ? self::EVO6_PLAYER : self::EVO5_PLAYER,
            'game'        => $game->code,
            'color'       => $team->color,
            'score'       => $team->score,
            'bonus'       => $team->bonus,
            'position'    => $team->position,
            'name'        => $team->name,
            'playerCount' => $team->playerCount,
            'id'          => $team->id,
        ];
        if ($team->tournamentTeamId !== null && isset($context->tournamentTeams[$team->tournamentTeamId])) {
            $data['tournamentTeam'] = $context->tournamentTeams[$team->tournamentTeamId]->idPublic;
        }

        return $data;
    }

    /** The player's skill, or in a group the average of the players of that name. */
    private function skill(Game $game, LegacyContext $context, string $name, int $own): int {
        if ($game->groupId === null || ! isset($context->groups[$game->groupId])) {
            return $own;
        }

        return $context->groupSkills[$game->groupId][Strings::toAscii($name)] ?? $own;
    }

    /**
     * Hits or deaths as a multiple of the expected ones, for a row that holds none: the legacy model computed it with
     * the regression models of the day.
     */
    private function relative(
        RegressionTarget $target,
        int              $value,
        Game             $game,
        AbstractMode     $mode,
        GameType         $type,
        ?LegacyTeam      $team,
        int              $playerCount,
    ): ?float {
        $key = $target->name . '/' . $type->value . '/' . $mode->id . '/' . $mode::class;
        if ( ! array_key_exists($key, $this->models)) {
            $this->models[$key] = new LacRegressionModels($this->regression, $mode)->model($target, $game, $type);
        }
        $model = $this->models[$key];
        if ($model !== null) {
            $inputs = $type === GameType::Team
                ? [$team->playerCount ?? 0, $playerCount - ($team->playerCount ?? 0) - 1, self::length($game)]
                : [$playerCount - 1, self::length($game)];
            $expected = RegressionCalculator::calculateRegressionPrediction($inputs, $model);
        } else {
            $enemies = $playerCount - ($mode->isSolo() ? 1 : $team?->playerCount);
            $mates = ($team->playerCount ?? 1) - 1;
            $expected = match (true) {
                $target === RegressionTarget::Hits && $mode->isTeam() === true => (2.5771 * $enemies) + (2.48007 * $mates) + 36.76356,
                $target === RegressionTarget::Hits                              => (2.05869 * $enemies) + 44.8715,
                $mode->isTeam() === true                                       => (2.730673 * $enemies) + (-0.0566788 * $mates) + 43.203734389,
                default                                                         => (4.01628957539 * $enemies) - 15.0000175286,
            };
        }
        if ($expected <= 0.0) {
            return null;
        }

        return 1 + (($value - $expected) / $expected);
    }

    /** The real length in minutes, as `Game::getRealGameLength()` counted it. */
    private static function length(Game $game): float {
        if ($game->end === null || $game->importTime === null || time() <= $game->end->getTimestamp() + ($game->timing->after ?? 0)) {
            return 0;
        }
        $diff = $game->start->diff($game->end);

        return (($diff->h * 3600) + ($diff->i * 60) + $diff->s) / 60;
    }

    /** @return array<string,int> */
    private static function scoring(ScoringRules $scoring): array {
        return [
            'deathOther'             => $scoring->deathOther ?? 0,
            'hitOther'               => $scoring->hitOther ?? 0,
            // Old games stored hitOwn here, which the migration reads as unknown: LaserLiga keeps getting that value
            'deathOwn'               => $scoring->deathOwn ?? $scoring->hitOwn ?? 0,
            'hitOwn'                 => $scoring->hitOwn ?? 0,
            'hitPod'                 => $scoring->hitPod ?? 0,
            'shot'                   => $scoring->shot ?? 0,
            'machineGun'             => $scoring->powerMachineGun ?? 0,
            'invisibility'           => $scoring->powerInvisibility ?? 0,
            'agent'                  => $scoring->powerAgent ?? 0,
            'shield'                 => $scoring->powerShield ?? 0,
            'highscore'              => $scoring->highscore ?? 0,
            'accuracyBonus'          => (AccuracyBonus::tryFrom($scoring->accuracyBonus ?? 0) ?? AccuracyBonus::OFF)->value,
            'accuracyThreshold'      => $scoring->accuracyThreshold ?? 0,
            'accuracyThresholdBonus' => $scoring->accuracyThresholdBonus ?? 0,
        ];
    }

    /** @return array<string,int|bool> */
    private static function zombie(ZombieRules $zombie): array {
        return [
            'on'               => $zombie->on,
            'lives'            => $zombie->lives,
            'ammo'             => $zombie->ammo,
            'infectHits'       => $zombie->infectHits,
            'zombieSpecial'    => $zombie->special,
            'zombieTeamNumber' => $zombie->teamNumber,
        ];
    }

    /** @return array<string,int|bool> */
    private static function vip(VipRules $vip): array {
        return [
            'on'                 => $vip->on,
            'lives'              => $vip->lives,
            'ammo'               => $vip->ammo,
            'respawn'            => $vip->respawn,
            'killTeam'           => $vip->killTeam,
            'vipHitScore'        => $vip->hitScore,
            'hitType'            => (HitType::tryFrom($vip->hitType) ?? HitType::NORMAL)->value,
            'blastShots'         => $vip->blastShots,
            'ignoreTeammateHits' => $vip->ignoreTeammateHits,
        ];
    }
}
