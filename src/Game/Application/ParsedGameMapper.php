<?php

declare(strict_types=1);

namespace App\Game\Application;

use App\GameModels\Game\Lasermaxx\Evo5\Game as Evo5Game;
use App\GameModels\Game\Lasermaxx\Evo5\Player as Evo5Player;
use App\GameModels\Game\Lasermaxx\Evo6\Game as Evo6Game;
use App\GameModels\Game\Lasermaxx\Evo6\Player as Evo6Player;
use App\GameModels\Game\Lasermaxx\Game as LaserMaxxGame;
use App\GameModels\Game\Lasermaxx\Player as LaserMaxxPlayer;
use App\GameModels\Game\Team as LegacyTeam;
use Lsr\LgDomain\Exception\InvalidGame;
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

/**
 * The game a result file was parsed into, as the domain's {@see Game} (LAC-31). The parser fills the application's
 * legacy models; this copies what it read and nothing it derived: skill and the relative values are the domain's
 * ({@see DomainImport}).
 *
 * Only finished games with a code: a game that is loaded or running stays with the legacy import.
 */
final class ParsedGameMapper
{
    /**
     * @param LaserMaxxGame<*, *> $parsed
     *
     * @throws InvalidGame When the game has no code or start, or the file contradicts itself
     */
    public function map(LaserMaxxGame $parsed): Game {
        $system = System::from($parsed::SYSTEM);
        if (empty($parsed->code) || $parsed->start === null) {
            throw new InvalidGame('Only a game with a code and a start can be imported: ' . ($parsed->resultsFile ?? ''));
        }
        $timing = $parsed->timing;
        $game = new Game(
            system           : $system,
            code             : $parsed->code,
            start            : $parsed->start,
            type             : GameType::from($parsed->gameType->value),
            // Uninitialized on a file without a STYLE line.
            modeName         : $parsed->modeName ?? null, // @phpstan-ignore nullCoalesce.property
            end              : $parsed->end,
            fileTime         : $parsed->fileTime,
            importTime       : $parsed->importTime,
            resultsFile      : $parsed->resultsFile,
            fileNumber       : $parsed->fileNumber ?? null,
            timing           : $timing === null ? null : new Timing($timing->before, $timing->gameLength, $timing->after),
            lives            : $parsed->lives,
            ammo             : $parsed->ammo,
            respawn          : $parsed->respawn,
            allowFriendlyFire: $parsed->allowFriendlyFire,
            musicId          : $parsed->music?->id,
            groupId          : $parsed->getGroup()?->id,
            meta             : $parsed->getMeta(),
            settings         : $this->settings($parsed),
        );

        $teams = [];
        foreach ($parsed->teams->getAll() as $legacy) {
            assert($legacy instanceof LegacyTeam);
            $team = new Team(
                $legacy->color,
                $legacy->name,
                $legacy->score,
                $legacy->bonus,
                $legacy->position,
                $legacy->tournamentTeam->id ?? null,
            );
            $game->addTeam($team);
            $teams[spl_object_id($legacy)] = $team;
        }

        $players = [];
        foreach ($parsed->players->getAll() as $legacy) {
            assert($legacy instanceof LaserMaxxPlayer);
            $player = new Player(
                $system,
                (int) $legacy->vest,
                $legacy->name,
                $legacy->score,
                shots             : $legacy->shots,
                accuracy          : $legacy->accuracy,
                hits              : $legacy->hits,
                deaths            : $legacy->deaths,
                position          : $legacy->position,
                hitsOther         : $legacy->hitsOther,
                hitsOwn           : $legacy->hitsOwn,
                deathsOther       : $legacy->deathsOther,
                deathsOwn         : $legacy->deathsOwn,
                userId            : $legacy->user?->id,
                tournamentPlayerId: $legacy->tournamentPlayer->id ?? null,
                stats             : $this->stats($legacy),
            );
            $game->addPlayer($player, $legacy->team === null ? null : $teams[spl_object_id($legacy->team)]);
            $players[$player->vest] = $player;
        }

        // The hit matrix as parsed, zero counts included.
        foreach ($parsed->players->getAll() as $legacy) {
            assert($legacy instanceof LaserMaxxPlayer);
            foreach ($legacy->hitPlayers ?? [] as $hit) {
                $players[(int) $legacy->vest]->addHits($players[(int) $hit->playerTarget->vest], $hit->count);
            }
        }

        return $game;
    }

    /**
     * @param LaserMaxxGame<*, *> $parsed
     */
    private function settings(LaserMaxxGame $parsed): ?GameSettings {
        if ( ! $parsed instanceof Evo5Game && ! $parsed instanceof Evo6Game) {
            return null;
        }
        $vip = $parsed->vipSettings ?? null;
        $vipRules = $vip === null ? new VipRules() : new VipRules(
            $vip->on,
            $vip->lives,
            $vip->ammo,
            $vip->respawn,
            $vip->killTeam,
            $vip->vipHitScore,
            $vip->hitType->value,
            $vip->blastShots,
            $vip->ignoreTeammateHits,
        );
        $zombie = $parsed->zombieSettings ?? null;
        $zombieRules = $zombie === null ? new ZombieRules() : new ZombieRules(
            $zombie->on,
            $zombie->lives,
            $zombie->ammo,
            $zombie->infectHits,
            $zombie->zombieSpecial,
            $zombie->zombieTeamNumber,
        );
        $switch = new SwitchRules($parsed->switchOn, $parsed->switchLives);

        $scoring = $parsed->scoring ?? null;
        $rules = $scoring === null ? new ScoringRules() : new ScoringRules(
            $scoring->hitOther,
            $scoring->hitOwn,
            $scoring->deathOther,
            $scoring->deathOwn,
            $scoring->hitPod,
            $scoring->shot,
            $scoring->machineGun,
            $scoring->invisibility,
            $scoring->agent,
            $scoring->shield,
            $scoring->highscore,
            $scoring->accuracyBonus->value,
            $scoring->accuracyThreshold,
            $scoring->accuracyThresholdBonus,
        );

        if ($parsed instanceof Evo5Game) {
            return new Evo5Settings(
                $rules,
                $parsed->reloadClips,
                $parsed->antiStalking,
                $parsed->blastShots,
                $vipRules,
                $zombieRules,
                $switch,
            );
        }

        $evo6Scoring = $parsed->scoring ?? null;

        return new Evo6Settings(
            $rules,
            $parsed->gameStyleType->value,
            $evo6Scoring?->encouragementBonus->value,
            $evo6Scoring?->encouragementBonusScore,
            $evo6Scoring?->power,
            $evo6Scoring?->penalty,
            $evo6Scoring?->activity,
            $evo6Scoring?->knockout,
            $parsed->reloadClips,
            $parsed->antiStalking,
            $parsed->blastShots,
            $parsed->triggerSpeed->value,
            $vipRules,
            $zombieRules,
            $parsed->hitGainSettings->ammo ?? 0,
            $parsed->hitGainSettings->lives ?? 0,
            $parsed->respawnSettings->respawnLives ?? 0,
            $switch,
        );
    }

    /**
     * @param LaserMaxxPlayer<*, *> $legacy
     */
    private function stats(LaserMaxxPlayer $legacy): ?PlayerStats {
        if ($legacy instanceof Evo5Player) {
            return new Evo5PlayerStats(
                $legacy->shotPoints,
                $legacy->scoreBonus,
                $legacy->scorePowers,
                $legacy->scoreMines,
                $legacy->scoreAccuracy,
                $legacy->scoreVip,
                $legacy->ammoRest,
                $legacy->livesRest,
                $legacy->minesHits,
                new BonusCounts(
                    $legacy->bonus->agent,
                    $legacy->bonus->invisibility,
                    $legacy->bonus->machineGun,
                    $legacy->bonus->shield,
                ),
                $legacy->vip,
                myLasermaxx: $legacy->myLasermaxx,
            );
        }
        if ($legacy instanceof Evo6Player) {
            return new Evo6PlayerStats(
                $legacy->shotPoints,
                $legacy->scoreBonus,
                $legacy->scorePowers,
                $legacy->scoreMines,
                $legacy->scoreAccuracy,
                $legacy->scoreVip,
                $legacy->scoreActivity,
                $legacy->scoreEncouragement,
                $legacy->scoreKnockout,
                $legacy->scorePenalty,
                $legacy->scoreReality,
                $legacy->ammoRest,
                $legacy->livesRest,
                $legacy->minesHits,
                $legacy->bonuses,
                $legacy->activity,
                $legacy->calories,
                $legacy->penaltyCount,
                $legacy->birthday,
                $legacy->vip,
                myLasermaxx: $legacy->myLasermaxx,
            );
        }

        return null;
    }
}
