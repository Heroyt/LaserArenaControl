<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\GameType;
use Lsr\LgDomain\Game\Player;
use Lsr\LgDomain\Game\Settings\Evo5Settings;
use Lsr\LgDomain\Game\Settings\Evo6Settings;
use Lsr\LgDomain\Game\Settings\GameSettings;
use Lsr\LgDomain\Game\Settings\ScoringRules;
use Lsr\LgDomain\Game\Settings\SwitchRules;
use Lsr\LgDomain\Game\Settings\VipRules;
use Lsr\LgDomain\Game\Settings\ZombieRules;
use Lsr\LgDomain\Game\Stats\BonusCounts;
use Lsr\LgDomain\Game\Stats\Evo5PlayerStats;
use Lsr\LgDomain\Game\Stats\Evo6PlayerStats;
use Lsr\LgDomain\Game\Stats\PlayerStats;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Game\Team;
use Lsr\LgDomain\Game\Timing;
use Lsr\LgDomain\Migration\Legacy\LegacyRow;

/**
 * The columns of the unified game tables of lsr/lg-domain and the domain objects they hold, in both directions.
 * Ids and the links between rows are the repository's.
 */
final class GameRows
{
    /**
     * A datetime column holds the wall time of the application's time zone.
     */
    public static function date(?DateTimeInterface $date): ?string {
        return $date === null
            ? null
            : DateTimeImmutable::createFromInterface($date)
                ->setTimezone(new DateTimeZone(date_default_timezone_get()))
                ->format('Y-m-d H:i:s');
    }

    /**
     * @return array<string,scalar|null> Columns of `games`, without the id
     */
    public static function gameValues(Game $game): array {
        return [
            'system'              => $game->system->value,
            'arena_id'            => $game->arenaId,
            'mode_code'           => $game->modeCode,
            'music_id'            => $game->musicId,
            'group_id'            => $game->groupId,
            'game_type'           => $game->type->value,
            'mode_name'           => $game->modeName,
            'code'                => $game->code,
            'start'               => self::date($game->start),
            'end'                 => self::date($game->end),
            'file_time'           => self::date($game->fileTime),
            'import_time'         => self::date($game->importTime),
            'synced_at'           => self::date($game->syncedAt),
            'results_file'        => $game->resultsFile,
            'file_number'         => $game->fileNumber,
            'timing_before'       => $game->timing?->before,
            'timing_game_length'  => $game->timing?->gameLength,
            'timing_after'        => $game->timing?->after,
            'respawn'             => $game->respawn,
            'lives'               => $game->lives,
            'ammo'                => $game->ammo,
            'allow_friendly_fire' => $game->allowFriendlyFire,
            'visited'             => $game->visited,
            'photos_secret'       => $game->photosSecret,
            'photos_public'       => $game->photosPublic,
            'meta'                => $game->meta === []
                ? null
                : json_encode($game->meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    public static function game(LegacyRow $row, ?GameSettings $settings): Game {
        $meta = $row->stringOrNull('meta');
        /** @var array<string,mixed> $decoded */
        $decoded = $meta === null ? [] : json_decode($meta, true, 512, JSON_THROW_ON_ERROR);
        $timing = $row->intOrNull('timing_before') === null
            && $row->intOrNull('timing_game_length') === null
            && $row->intOrNull('timing_after') === null
            ? null
            : new Timing($row->int('timing_before'), $row->int('timing_game_length'), $row->int('timing_after'));

        $game = new Game(
            system           : System::from($row->string('system')),
            code             : $row->string('code'),
            start            : new DateTimeImmutable($row->string('start')),
            type             : GameType::from($row->string('game_type')),
            modeName         : $row->stringOrNull('mode_name'),
            modeCode         : $row->stringOrNull('mode_code'),
            end              : $row->date('end'),
            fileTime         : $row->date('file_time'),
            importTime       : $row->date('import_time'),
            syncedAt         : $row->date('synced_at'),
            resultsFile      : $row->stringOrNull('results_file'),
            fileNumber       : $row->intOrNull('file_number'),
            timing           : $timing,
            lives            : $row->intOrNull('lives'),
            ammo             : $row->intOrNull('ammo'),
            respawn          : $row->intOrNull('respawn'),
            allowFriendlyFire: $row->boolOrNull('allow_friendly_fire'),
            arenaId          : $row->intOrNull('arena_id'),
            musicId          : $row->intOrNull('music_id'),
            groupId          : $row->intOrNull('group_id'),
            visited          : $row->bool('visited'),
            photosSecret     : $row->stringOrNull('photos_secret'),
            photosPublic     : $row->bool('photos_public'),
            meta             : $decoded,
            settings         : $settings,
        );
        $game->assignId($row->int('id'));

        return $game;
    }

    /**
     * @return array<string,scalar|null> Columns of `game_teams`, without the id and the game
     */
    public static function teamValues(Team $team): array {
        return [
            'tournament_team_id' => $team->tournamentTeamId,
            'color'              => $team->color,
            'score'              => $team->score,
            'bonus'              => $team->bonus,
            'position'           => $team->position,
            'name'               => $team->name,
        ];
    }

    public static function team(LegacyRow $row): Team {
        $team = new Team(
            $row->intOrNull('color'),
            $row->string('name'),
            $row->int('score'),
            $row->intOrNull('bonus'),
            $row->int('position'),
            $row->intOrNull('tournament_team_id'),
        );
        $team->assignId($row->int('id'));

        return $team;
    }

    /**
     * @return array<string,scalar|null> Columns of `game_players`, without the id, the game and the team
     */
    public static function playerValues(Player $player): array {
        return [
            'system'               => $player->system->value,
            'user_id'              => $player->userId,
            'tournament_player_id' => $player->tournamentPlayerId,
            'roster_member_id'     => $player->rosterMemberId,
            'name'                 => $player->name,
            'score'                => $player->score,
            'skill'                => $player->skill,
            'vest'                 => $player->vest,
            'shots'                => $player->shots,
            'accuracy'             => $player->accuracy,
            'hits'                 => $player->hits,
            'deaths'               => $player->deaths,
            'position'             => $player->position,
            'hits_other'           => $player->hitsOther,
            'hits_own'             => $player->hitsOwn,
            'deaths_other'         => $player->deathsOther,
            'deaths_own'           => $player->deathsOwn,
        ];
    }

    public static function player(System $system, LegacyRow $row, ?PlayerStats $stats): Player {
        $player = new Player(
            $system,
            $row->int('vest'),
            $row->string('name'),
            $row->int('score'),
            $row->int('skill'),
            $row->int('shots'),
            $row->int('accuracy'),
            $row->int('hits'),
            $row->int('deaths'),
            $row->int('position'),
            $row->int('hits_other'),
            $row->int('hits_own'),
            $row->int('deaths_other'),
            $row->int('deaths_own'),
            $row->intOrNull('user_id'),
            $row->intOrNull('tournament_player_id'),
            $stats,
            $row->intOrNull('roster_member_id'),
        );
        $player->assignId($row->int('id'));

        return $player;
    }

    /** The settings table of the system; LaserForce has no extension tables yet. */
    public static function settingsTable(System $system): ?string {
        return match ($system) {
            System::Evo5, System::Evo6 => 'game_settings_' . $system->value,
            System::LaserForce         => null,
        };
    }

    /** The statistics table of the system; LaserForce has no extension tables yet. */
    public static function statsTable(System $system): ?string {
        return match ($system) {
            System::Evo5, System::Evo6 => 'game_player_stats_' . $system->value,
            System::LaserForce         => null,
        };
    }

    /**
     * @return array<string,scalar|null>|null Columns of the system's settings table, without the game
     */
    public static function settingsValues(?GameSettings $settings): ?array {
        if ( ! $settings instanceof Evo5Settings && ! $settings instanceof Evo6Settings) {
            return null;
        }
        $scoring = $settings->scoring;
        $vip = $settings->vip;
        $zombie = $settings->zombie;
        $values = [
            'scoring_hit_other'                => $scoring->hitOther,
            'scoring_hit_own'                  => $scoring->hitOwn,
            'scoring_death_other'              => $scoring->deathOther,
            'scoring_death_own'                => $scoring->deathOwn,
            'scoring_hit_pod'                  => $scoring->hitPod,
            'scoring_shot'                     => $scoring->shot,
            'scoring_power_machine_gun'        => $scoring->powerMachineGun,
            'scoring_power_invisibility'       => $scoring->powerInvisibility,
            'scoring_power_agent'              => $scoring->powerAgent,
            'scoring_power_shield'             => $scoring->powerShield,
            'scoring_highscore'                => $scoring->highscore,
            'scoring_accuracy_bonus'           => $scoring->accuracyBonus,
            'scoring_accuracy_threshold'       => $scoring->accuracyThreshold,
            'scoring_accuracy_threshold_bonus' => $scoring->accuracyThresholdBonus,
            'reload_clips'                     => $settings->reloadClips,
            'anti_stalking'                    => $settings->antiStalking,
            'blast_shots'                      => $settings->blastShots,
            'vip_on'                           => $vip->on,
            'vip_lives'                        => $vip->lives,
            'vip_ammo'                         => $vip->ammo,
            'vip_respawn'                      => $vip->respawn,
            'vip_kill_team'                    => $vip->killTeam,
            'vip_hit_score'                    => $vip->hitScore,
            'vip_hit_type'                     => $vip->hitType,
            'vip_blast_shots'                  => $vip->blastShots,
            'vip_ignore_teammate_hits'         => $vip->ignoreTeammateHits,
            'zombie_on'                        => $zombie->on,
            'zombie_lives'                     => $zombie->lives,
            'zombie_ammo'                      => $zombie->ammo,
            'zombie_infect_hits'               => $zombie->infectHits,
            'zombie_special'                   => $zombie->special,
            'zombie_team_number'               => $zombie->teamNumber,
            'switch_on'                        => $settings->switch->on,
            'switch_lives'                     => $settings->switch->lives,
        ];
        if ($settings instanceof Evo6Settings) {
            $values += [
                'game_style_type'                   => $settings->gameStyleType,
                'scoring_encouragement_bonus'       => $settings->encouragementBonus,
                'scoring_encouragement_bonus_score' => $settings->encouragementBonusScore,
                'scoring_power'                     => $settings->power,
                'scoring_penalty'                   => $settings->penalty,
                'scoring_activity'                  => $settings->activity,
                'scoring_knockout'                  => $settings->knockout,
                'trigger_speed'                     => $settings->triggerSpeed,
                'hit_gain_ammo'                     => $settings->hitGainAmmo,
                'hit_gain_lives'                    => $settings->hitGainLives,
                'respawn_lives'                     => $settings->respawnLives,
            ];
        }

        return $values;
    }

    public static function settings(System $system, LegacyRow $row): GameSettings {
        $scoring = new ScoringRules(
            $row->intOrNull('scoring_hit_other'),
            $row->intOrNull('scoring_hit_own'),
            $row->intOrNull('scoring_death_other'),
            $row->intOrNull('scoring_death_own'),
            $row->intOrNull('scoring_hit_pod'),
            $row->intOrNull('scoring_shot'),
            $row->intOrNull('scoring_power_machine_gun'),
            $row->intOrNull('scoring_power_invisibility'),
            $row->intOrNull('scoring_power_agent'),
            $row->intOrNull('scoring_power_shield'),
            $row->intOrNull('scoring_highscore'),
            $row->intOrNull('scoring_accuracy_bonus'),
            $row->intOrNull('scoring_accuracy_threshold'),
            $row->intOrNull('scoring_accuracy_threshold_bonus'),
        );
        $vip = new VipRules(
            $row->bool('vip_on'),
            $row->int('vip_lives'),
            $row->int('vip_ammo'),
            $row->int('vip_respawn', 5),
            $row->bool('vip_kill_team'),
            $row->int('vip_hit_score'),
            $row->int('vip_hit_type'),
            $row->bool('vip_blast_shots'),
            $row->bool('vip_ignore_teammate_hits'),
        );
        $zombie = new ZombieRules(
            $row->bool('zombie_on'),
            $row->int('zombie_lives'),
            $row->int('zombie_ammo'),
            $row->int('zombie_infect_hits'),
            $row->bool('zombie_special'),
            $row->int('zombie_team_number'),
        );
        $switch = new SwitchRules($row->bool('switch_on'), $row->int('switch_lives'));

        return match ($system) {
            System::Evo5 => new Evo5Settings(
                $scoring,
                $row->int('reload_clips'),
                $row->bool('anti_stalking'),
                $row->bool('blast_shots'),
                $vip,
                $zombie,
                $switch,
            ),
            default      => new Evo6Settings(
                $scoring,
                $row->int('game_style_type'),
                $row->intOrNull('scoring_encouragement_bonus'),
                $row->intOrNull('scoring_encouragement_bonus_score'),
                $row->intOrNull('scoring_power'),
                $row->intOrNull('scoring_penalty'),
                $row->intOrNull('scoring_activity'),
                $row->intOrNull('scoring_knockout'),
                $row->int('reload_clips'),
                $row->bool('anti_stalking'),
                $row->bool('blast_shots'),
                $row->int('trigger_speed'),
                $vip,
                $zombie,
                $row->int('hit_gain_ammo'),
                $row->int('hit_gain_lives'),
                $row->int('respawn_lives'),
                $switch,
            ),
        };
    }

    /**
     * @return array<string,scalar|null>|null Columns of the system's statistics table, without the player
     */
    public static function statsValues(?PlayerStats $stats): ?array {
        if ( ! $stats instanceof Evo5PlayerStats && ! $stats instanceof Evo6PlayerStats) {
            return null;
        }
        $values = [
            'shot_points'     => $stats->shotPoints,
            'score_bonus'     => $stats->scoreBonus,
            'score_powers'    => $stats->scorePowers,
            'score_mines'     => $stats->scoreMines,
            'score_accuracy'  => $stats->scoreAccuracy,
            'score_vip'       => $stats->scoreVip,
            'ammo_rest'       => $stats->ammoRest,
            'lives_rest'      => $stats->livesRest,
            'mines_hits'      => $stats->minesHits,
            'vip'             => $stats->vip,
            'relative_hits'   => $stats->relativeHits,
            'relative_deaths' => $stats->relativeDeaths,
            'my_lasermaxx'    => $stats->myLasermaxx,
        ];
        if ($stats instanceof Evo5PlayerStats) {
            $values += [
                'bonus_agent'        => $stats->bonus->agent,
                'bonus_invisibility' => $stats->bonus->invisibility,
                'bonus_machine_gun'  => $stats->bonus->machineGun,
                'bonus_shield'       => $stats->bonus->shield,
            ];
        } else {
            $values += [
                'score_activity'      => $stats->scoreActivity,
                'score_encouragement' => $stats->scoreEncouragement,
                'score_knockout'      => $stats->scoreKnockout,
                'score_penalty'       => $stats->scorePenalty,
                'score_reality'       => $stats->scoreReality,
                'bonuses'             => $stats->bonuses,
                'activity'            => $stats->activity,
                'calories'            => $stats->calories,
                'penalty_count'       => $stats->penaltyCount,
                'birthday'            => $stats->birthday,
            ];
        }

        return $values;
    }

    public static function stats(System $system, LegacyRow $row): PlayerStats {
        return match ($system) {
            System::Evo5 => new Evo5PlayerStats(
                $row->int('shot_points'),
                $row->int('score_bonus'),
                $row->int('score_powers'),
                $row->int('score_mines'),
                $row->int('score_accuracy'),
                $row->int('score_vip'),
                $row->int('ammo_rest'),
                $row->intOrNull('lives_rest'),
                $row->int('mines_hits'),
                new BonusCounts(
                    $row->int('bonus_agent'),
                    $row->int('bonus_invisibility'),
                    $row->int('bonus_machine_gun'),
                    $row->int('bonus_shield'),
                ),
                $row->bool('vip'),
                $row->floatOrNull('relative_hits'),
                $row->floatOrNull('relative_deaths'),
                $row->string('my_lasermaxx'),
            ),
            default      => new Evo6PlayerStats(
                $row->int('shot_points'),
                $row->int('score_bonus'),
                $row->int('score_powers'),
                $row->int('score_mines'),
                $row->int('score_accuracy'),
                $row->int('score_vip'),
                $row->int('score_activity'),
                $row->int('score_encouragement'),
                $row->int('score_knockout'),
                $row->int('score_penalty'),
                $row->int('score_reality'),
                $row->int('ammo_rest'),
                $row->intOrNull('lives_rest'),
                $row->int('mines_hits'),
                $row->int('bonuses'),
                $row->int('activity'),
                $row->int('calories'),
                $row->int('penalty_count'),
                $row->bool('birthday'),
                $row->bool('vip'),
                $row->floatOrNull('relative_hits'),
                $row->floatOrNull('relative_deaths'),
                $row->string('my_lasermaxx'),
            ),
        };
    }
}
