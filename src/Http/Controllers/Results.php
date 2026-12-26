<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\App;
use App\Core\Info;
use App\Game\Application\Query\GameFilter;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Application\View\GameView;
use App\Game\Application\View\GameViews;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\Game;
use App\GameModels\Game\PrintStyle;
use App\GameModels\Game\PrintTemplate;
use App\Services\ResultPrintService;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Lsr\Core\Requests\Request;
use Lsr\Exceptions\TemplateDoesNotExistException;
use Lsr\Logging\Exceptions\DirectoryCreationException;
use Lsr\ObjectValidation\Exceptions\ValidationException;
use Lsr\Orm\Exceptions\ModelNotFoundException;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Spiral\RoadRunner\Metrics\Metrics;
use Throwable;
use Tracy\Debugger;

class Results extends Controller
{
    protected string $title = 'Results';
    protected string $description = '';

    public function __construct(
        private readonly ResultPrintService $printService,
        private readonly Metrics            $metrics,
        private readonly UnifiedGamesSwitch $unified,
        private readonly GameViews          $views,
    ) {
    }

    /**
     * @param  Request  $request
     *
     * @return ResponseInterface
     * @throws TemplateDoesNotExistException
     * @throws Throwable
     * @throws ValidationException
     */
    public function show(Request $request): ResponseInterface {
        // The controller is one service for every request of a worker: nothing an earlier one chose may stay.
        $this->params['selected'] = null;
        $this->params['games'] = [];
        $code = isset($request->params['code']) ? (string) $request->params['code'] : null;
        return $this->unified->enabled ? $this->showUnified($request, $code) : $this->showLegacy($request, $code);
    }

    /**
     * @throws TemplateDoesNotExistException
     * @throws Throwable
     * @throws ValidationException
     */
    private function showLegacy(Request $request, ?string $code): ResponseInterface {
        $rows = GameFactory::queryGames(true)->orderBy('start')->desc()->limit(10)->fetchAll(cache: false);
        if (count($rows) === 0) {
            return $this->view('pages/results/noGames');
        }
        $selected = null;
        $games = [];
        if ($code !== null) {
            $selected = GameFactory::getByCode($code);
            if ($selected === null) {
                return $this->view('errors/E404')->withStatus(404);
            }
            // Check if game already exists
            $found = false;
            foreach ($rows as $row) {
                if ($row->code === $code) {
                    $found = true;
                    break;
                }
            }
            if ( ! $found) {
                $games[] = $selected;
            }
        }
        foreach ($rows as $row) {
            $games[] = GameFactory::getByCode($row->code);
        }
        return $this->showGames($request, $games, $selected);
    }

    /**
     * @throws TemplateDoesNotExistException
     * @throws Throwable
     * @throws ValidationException
     */
    private function showUnified(Request $request, ?string $code): ResponseInterface {
        $games = $this->views->find(new GameFilter(finished: true), limit: 10);
        if ($games === []) {
            return $this->view('pages/results/noGames');
        }
        $selected = null;
        if ($code !== null) {
            $selected = array_find($games, static fn (GameView $game): bool => $game->code === $code);
            if ($selected === null) {
                // An older or an unfinished game is listed beside the latest ones
                $selected = $this->views->byCode($code);
                if ($selected === null) {
                    return $this->view('errors/E404')->withStatus(404);
                }
                array_unshift($games, $selected);
            }
        }
        return $this->showGames($request, $games, $selected);
    }

    /**
     * @param list<Game<*, *>|GameView|null> $games
     * @param Game<*, *>|GameView|null $selected
     *
     * @throws TemplateDoesNotExistException
     * @throws Throwable
     * @throws ValidationException
     */
    private function showGames(Request $request, array $games, Game|GameView|null $selected): ResponseInterface {
        usort(
            $games,
            static function (Game|GameView|null $game1, Game|GameView|null $game2) {
                return $game2?->start?->getTimestamp() - $game1?->start?->getTimestamp();
            },
        );
        $this->params['games'] = $games;
        $this->params['selected'] = $selected ?? $games[0] ?? null;
        $this->params['selectedStyle'] = (int) $request->getGet('style', PrintStyle::getActiveStyleId());
        /** @var string $defaultPrintTemplate */
        $defaultPrintTemplate = Info::get('default_print_template', 'default');
        $this->params['selectedTemplate'] = $request->getGet('template', $defaultPrintTemplate);
        $this->params['styles'] = PrintStyle::getAll();
        $this->params['templates'] = PrintTemplate::getAll();
        return $this->view('pages/results/index');
    }

    /**
     * @param  non-empty-string  $template
     *
     * @throws Throwable
     * @throws DirectoryCreationException
     * @throws ModelNotFoundException
     * @throws ValidationException
     * @throws TemplateDoesNotExistException
     */
    public function printGame(
        Request $request,
        string  $code = '',
        int     $copies = 1,
        string  $template = 'default',
        ?int    $style = null,
    ): ResponseInterface {
        $copies = max(1, $copies);
        $style ??= PrintStyle::getActiveStyleId();
        $cache = ! ($request->getGet('nocache', 0));
        //$colorless = ($request->params['type'] ?? 'color') === 'colorless';

        $game = $code === 'last' ? $this->printService->findLastGame() : $this->printService->findGame($code);

        if ($game === null) {
            return $this->respond('Game not found', 404);
        }

        if ( ! ($request->getGet('html', 0))) {
            $pdfFile = $this->printService->getResultsPdf($game, $style, $template, $copies, $cache);
            if (file_exists($pdfFile)) {
                /** @var non-empty-string[] $labels */
                $labels = [App::getShortLanguageCode(), $template];
                $this->metrics->add('results_printed', $copies, $labels);
                $this->metrics->add('games_printed', 1, $labels);

                $file = fopen($pdfFile, 'rb');
                if ($file === false) {
                    return $this->respond(new ErrorResponse('Cannot read PDF file'), 500);
                }
                return new Response(
                    200,
                    ['Content-Type' => 'application/pdf;filename=results.pdf'],
                    $file,
                );
            }
        }
        Debugger::$showBar = (bool) $request->getGet('tracy', 0);
        return $this->respond(
            $this->printService->getResultsHtml($game, $style, $template, $copies, $cache),
        );
    }
}
