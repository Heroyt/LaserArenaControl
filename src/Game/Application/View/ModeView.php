<?php

declare(strict_types=1);

namespace App\Game\Application\View;

use App\GameModels\Game\GameModes\AbstractMode;
use App\GameModels\Game\GameModes\CustomResultsMode;
use App\GameModels\Game\Lasermaxx\GameModes\Zakladny;
use App\GameModels\Game\ModeSettings;
use Lsr\Lg\Results\Enums\GameModeType;

/**
 * The mode of a {@see GameView}: the settings of the legacy mode (`game_modes`), and its rules applied to the view,
 * which the legacy mode classes do not accept.
 */
class ModeView
{
    public int $id {
        get => $this->mode->id ?? 0;
    }
    public string $name {
        get => $this->mode->name;
    }
    public GameModeType $type {
        get => $this->mode->type;
    }
    public bool $rankable {
        get => $this->mode->rankable;
    }
    public ModeSettings $settings {
        get => $this->mode->settings;
    }

    protected function __construct(public readonly AbstractMode $mode) {
    }

    public static function of(AbstractMode $mode): self {
        return match (true) {
            $mode instanceof Zakladny          => new ZakladnyModeView($mode),
            $mode instanceof CustomResultsMode => new CustomResultsModeView($mode),
            default                            => new self($mode),
        };
    }

    public function getName(): string {
        return $this->mode->getName();
    }

    public function isSolo(): bool {
        return $this->mode->isSolo();
    }

    public function isTeam(): bool {
        return $this->mode->isTeam();
    }

    /**
     * The winner by score: a team in team modes (null: a draw of two teams), else a player.
     */
    public function getWin(GameView $game): PlayerView|TeamView|null {
        if ($this->isTeam()) {
            $teams = $game->teamsSorted;
            $team = $teams->first();
            if (count($teams) === 2 && $team?->getScore() === $teams->last()?->getScore()) {
                return null;
            }
            return $team;
        }
        return $game->playersSorted->first();
    }
}
