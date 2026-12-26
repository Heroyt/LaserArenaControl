<?php

declare(strict_types=1);

namespace App\Game\Application\View;

use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameReader;
use App\Game\Application\Query\GameSort;
use App\Game\Application\Query\GameStatistics;
use App\Game\Application\Query\StoredGame;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\GameModes\AbstractMode;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\LgDomain\Game\System;

/**
 * Games of the unified tables for templates and screens. Loading games costs the queries of {@see GameReader}, plus the
 * legacy mode rows; music is loaded when asked for.
 */
final readonly class GameViews
{
    public function __construct(
        private GameReader     $reader,
        private GameStatistics $statistics,
    ) {
    }

    public function byCode(string $code): ?GameView {
        $stored = $this->reader->byCode($code);
        return $stored === null ? null : $this->fromStored($stored);
    }

    public function byId(int $id): ?GameView {
        $stored = $this->reader->byId($id);
        return $stored === null ? null : $this->fromStored($stored);
    }

    /**
     * @param int<0,max>|null $limit
     * @param int<0,max> $offset
     *
     * @return list<GameView> In the order asked for
     */
    public function find(
        GameFilter $filter,
        GameSort   $sort = GameSort::Start,
        bool       $descending = true,
        ?int       $limit = null,
        int        $offset = 0,
    ): array {
        // Games of one mode share its view, so a list looks every mode up once
        $modes = [];
        $views = [];
        foreach ($this->reader->find($filter, $sort, $descending, $limit, $offset) as $stored) {
            $key = $stored->game->system->value . ':' . ($stored->modeNumber ?? ':' . $stored->game->modeName);
            $views[] = $this->view($stored, $modes[$key] ??= ModeView::of($this->mode($stored)));
        }
        return $views;
    }

    /** The finished game that ended last */
    public function latest(): ?GameView {
        return $this->find(new GameFilter(finished: true), GameSort::End, limit: 1)[0] ?? null;
    }

    public function fromStored(StoredGame $stored): GameView {
        return $this->view($stored, ModeView::of($this->mode($stored)));
    }

    /** The day of the game, of the games of its system */
    public function today(GameView $game): TodayView {
        return new TodayView($this->statistics, new GameFilter(systems: [$game->system], from: $game->start, to: $game->start));
    }

    private function view(StoredGame $stored, ModeView $mode): GameView {
        return match ($stored->game->system) {
            System::Evo5 => new Evo5GameView($stored->game, $mode),
            System::Evo6 => new Evo6GameView($stored->game, $mode),
            default      => new GameView($stored->game, $mode),
        };
    }

    /**
     * The legacy mode object the legacy model of this game would have (`Game::loadMode()`). Without a mode number the
     * legacy model looks the mode up by its name as a team mode, whatever the game's type: it loads the mode before the
     * type. A migrated game is shown the same way.
     */
    private function mode(StoredGame $stored): AbstractMode {
        $system = $stored->game->system->value;
        if ($stored->modeNumber !== null) {
            $mode = GameModeFactory::getById($stored->modeNumber, ['system' => $system]);
            if ($mode !== null) {
                return $mode;
            }
        }
        return $stored->game->modeName === null
            ? GameModeFactory::findModeObject($system, null, GameModeType::TEAM)
            : GameModeFactory::find($stored->game->modeName, GameModeType::TEAM, $system);
    }
}
