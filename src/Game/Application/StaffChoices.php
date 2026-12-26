<?php

declare(strict_types=1);

namespace App\Game\Application;

use App\Game\Application\Query\StoredGame;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\Lasermaxx\Game as LaserMaxxGame;
use App\GameModels\Game\Lasermaxx\Player as LaserMaxxPlayer;
use App\GameModels\Game\Lasermaxx\Team as LaserMaxxTeam;
use App\Models\GameGroup;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\LgDomain\Game\Game;
use Lsr\Orm\Exceptions\ModelNotFoundException;

/**
 * What the staff may have changed of a stored game stays when its result file is written again: the mode (its legacy
 * number, title, type and catalogue code, with the teams a change to a solo mode left) and the group, also a group the
 * game was taken out of. The file sets them only for a game that is not stored yet; it renews the results and the hits,
 * with the scores of the mode that is set. This is the one place of that rule.
 */
final class StaffChoices
{
    /**
     * Before the game is mapped to the domain: the mode, title, type, teams and group of the stored game replace the
     * ones of the file.
     *
     * @param LaserMaxxGame<*, *> $parsed
     */
    public static function keep(LaserMaxxGame $parsed, StoredGame $stored): void {
        $game = $stored->game;
        $fileMode = $parsed->mode?->id;
        if ($stored->modeNumber !== null) {
            $parsed->mode = GameModeFactory::getById($stored->modeNumber, ['system' => $parsed::SYSTEM]) ?? $parsed->mode;
        }
        if ($game->modeName !== null) {
            $parsed->modeName = $game->modeName;
        }
        if ($parsed->gameType->value !== $game->type->value) {
            $parsed->gameType = GameModeType::from($game->type->value);
            foreach ($parsed->players->getAll() as $player) {
                assert($player instanceof LaserMaxxPlayer);
                $color = $game->player((int) $player->vest)?->team?->color;
                $team = $color === null ? null : $parsed->teams->get($color);
                if ($team instanceof LaserMaxxTeam) {
                    $player->team = $team;
                }
            }
        }
        if ($parsed->mode?->id !== $fileMode) {
            // The file's scores are those of its own mode: take the ones of the stored mode, as a change of mode does.
            $parsed->dropScoreBonus();
            $parsed->recalculateScores();
        }
        try {
            $parsed->group = $game->groupId === null ? null : GameGroup::get($game->groupId);
        } catch (ModelNotFoundException) {
            $parsed->group = null;
        }
    }

    /**
     * The mapped game keeps the catalogue mode it has: it may not be what the mapping gives its title today.
     */
    public static function keepCatalogueMode(Game $game, StoredGame $stored): void {
        $game->modeCode = $stored->game->modeCode;
    }
}
