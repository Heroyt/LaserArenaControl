<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameIndex;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Application\View\GameView;
use App\Game\Application\View\GameViews;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\Game;
use DateTimeImmutable;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Request;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\Logging\Exceptions\DirectoryCreationException;
use Lsr\ObjectValidation\Exceptions\ValidationException;
use Psr\Http\Message\ResponseInterface;

class GamesList extends Controller
{
    protected string $title = 'Seznam her';
    protected string $description = '';

    public function __construct(
        private readonly UnifiedGamesSwitch $unified,
        private readonly GameIndex          $games,
        private readonly GameViews          $views,
    ) {
    }

    public function show(Request $request): ResponseInterface {
        /** @var string $date */
        $date = $request->getGet('date', 'now');
        $day = new DateTimeImmutable($date);
        $this->params['date'] = $day;
        if ($this->unified->enabled) {
            $this->params['games'] = $this->views->find(new GameFilter(from: $day, to: $day, finished: true));
            $this->params['gameCountsPerDay'] = $this->countsPerDay();
        } else {
            $this->params['games'] = GameFactory::getByDate($day, true);
            $this->params['gameCountsPerDay'] = GameFactory::getGamesCountPerDay('d.m.Y', true);
        }
        return $this->view('pages/games-list/index');
    }

    /** @return array<string,int> Finished games by their day, as the calendar reads them */
    private function countsPerDay(): array {
        $counts = [];
        foreach ($this->games->countsPerDay(new GameFilter(finished: true)) as $day => $count) {
            $counts[new DateTimeImmutable($day)->format('d.m.Y')] = $count;
        }
        return $counts;
    }

    public function game(): ResponseInterface {
        return $this->view('pages/dashboard/index');
    }

    /**
     * @param  Game<*, *>|GameView  $game
     *
     * @return bool
     * @throws ValidationException
     * @throws DirectoryCreationException
     */
    public function checkGameTeamScores(Game|GameView $game): bool {
        if ($game->gameType !== GameModeType::TEAM) {
            return true;
        }

        foreach ($game->players as $player) {
            if ($player->score > 0) {
                return true;
            }
        }
        return false;
    }
}
