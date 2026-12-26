<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Core\Info;
use App\CQRS\Commands\AssignGameModeCommand;
use App\CQRS\Commands\RecalculateScoresCommand;
use App\CQRS\Commands\RecalculateSkillsCommand;
use App\Exceptions\GameModeNotFoundException;
use App\Game\Application\LegacyFormat\LegacyGameData;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Application\View\GameView;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\Game;
use App\Gate\GateGames;
use App\Http\Controllers\WithGameCodeParam;
use DateTimeImmutable;
use JsonException;
use Lsr\Core\Config;
use Lsr\Core\Controllers\ApiController;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Lsr\Core\Requests\Dto\SuccessResponse;
use Lsr\Core\Requests\Enums\ErrorType;
use Lsr\Core\Requests\Request;
use Lsr\CQRS\CommandBus;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Used for getting information about current games
 */
class GameHelpers extends ApiController
{
    use WithGameCodeParam;

    public function __construct(
        private readonly Config             $config,
        private readonly CommandBus         $commandBus,
        private readonly UnifiedGamesSwitch $unified,
        private readonly GateGames          $games,
        private readonly LegacyGameData     $legacyData,
    ) {
    }

    public function getLoadedGameInfo(Request $request): ResponseInterface {
        // Allow for filtering games just from one system
        /** @var string $system */
        $system = $request->getGet('system', 'all');
        /** @var string[] $systems */
        $systems = [$system];

        // Fallback to all available systems
        if ($system === 'all') {
            $systems = GameFactory::getSupportedSystems();
        }

        $now = time();

        $game = null;
        $allGames = [];
        $unified = $this->unified->enabled;

        $gameLoadedTime = (int) ($this->config->getConfig('ENV')['GAME_LOADED_TIME'] ?? 300);
        $gameStartedTime = (int) ($this->config->getConfig('ENV')['GAME_STARTED_TIME'] ?? 1800);

        // Try to find the last loaded or started games in selected systems
        foreach ($systems as $system) {
            $started = $unified
                ? $this->games->fromState($this->games->read($system . '-game-started', useCache: true))
                : Info::get($system . '-game-started');
            $allGames['started'] = $started;
            if (($started instanceof Game || $started instanceof GameView) && ($now - $started->start?->getTimestamp()) <= $gameStartedTime) {
                if (isset($this->game) && $this->game->fileTime > $started->fileTime) {
                    continue;
                }
                if ($started instanceof Game) {
                    $started->end = null;
                }
                $game = $started;
                continue;
            }

            $loaded = $unified
                ? $this->games->fromState($this->games->read($system . '-game-loaded', useCache: true))
                : Info::get($system . '-game-loaded');
            $allGames['loaded'] = $loaded;
            if (($loaded instanceof Game || $loaded instanceof GameView) && ($now - $loaded->fileTime?->getTimestamp()) <= $gameLoadedTime) {
                if (isset($this->game) && $this->game->fileTime > $loaded->fileTime) {
                    continue;
                }
                $game = $loaded;
            }
        }

        if ( ! isset($game)) {
            // A view of a stored game is the whole graph of the game, which no answer can carry: its code names it
            $named = array_map(static fn (mixed $state): mixed => $state instanceof GameView ? $state->code : $state, $allGames);
            return $this->respond(
                new ErrorResponse('No game found', ErrorType::NOT_FOUND, values: ['games' => $named]),
                404,
            );
        }

        $data = [
            'currentServerTime' => time(),
            'started'           => $game->isStarted(),
            'finished'          => $game->isFinished(),
            'ended' => $game instanceof GameView ? $game->isFinished() : $game->isEnded(),
            'loadTime'          => $game->fileTime?->getTimestamp(),
            'startTime'         => $game->start?->getTimestamp(),
            'endTime'           => $game->end?->getTimestamp(),
            'importTime'        => $game->importTime?->getTimestamp(),
            'gameLength'        => ! isset($game->timing) ? 0 : ($game->timing->gameLength * 60),
            'playerCount'       => $game->playerCount,
            'teamCount'         => count($game->teams),
            'mode'              => $game instanceof GameView ? $game->mode?->mode : $game->mode,
            'game'              => $game instanceof GameView ? $this->legacyJson($game) : $game,
        ];

        if ($game instanceof \App\GameModels\Game\Lasermaxx\Game) {
            $data['fileNum'] = $game->resultsFile;
            $data['playEndTime'] = $game->playEnd?->getTimestamp();
            $data['realEndTime'] = $game->realEnd?->getTimestamp();
        } elseif ($game instanceof GameView) {
            // Stored games have neither time
            $data['fileNum'] = $game->resultsFile;
            $data['playEndTime'] = null;
            $data['realEndTime'] = null;
        }

        return $this->respond($data);
    }

    /**
     * @return ResponseInterface
     */
    public function getGateGameInfo(): ResponseInterface {
        $game = $this->unified->enabled
            ? $this->games->fromState($this->games->read('gate-game', useCache: true))
            : Info::get('gate-game');

        if ($game instanceof GameView) {
            // Shown on the gate as ended when the staff set it
            $gateTime = Info::get('gate-time');
            if (is_int($gateTime)) {
                $game->domain->end = new DateTimeImmutable()->setTimestamp($gateTime);
            }
        } elseif ( ! ($game instanceof Game)) {
            return $this->respond(new ErrorResponse('No game found', ErrorType::NOT_FOUND), 404);
        }

        return $this->respond(
            [
                'currentServerTime' => time(),
                'gateTime'          => Info::get('gate-time'),
                'started'     => $game->isStarted(),
                'finished'    => $game->isFinished(),
                'loadTime'          => $game->fileTime?->getTimestamp(),
                'startTime'         => $game->start?->getTimestamp(),
                'gameLength'        => ! isset($game->timing) ? 0 : ($game->timing->gameLength * 60),
                'playerCount' => count($game->players),
                'teamCount'   => count($game->teams),
                'mode'        => $game instanceof GameView ? $game->mode?->mode : $game->mode,
            ],
        );
    }

    /**
     * A game of the unified tables shown as loaded, in the JSON of the legacy models.
     *
     * @return array<string,mixed>
     * @throws Throwable
     */
    private function legacyJson(GameView $game): array {
        $stored = $this->games->stored($game->code);
        assert($stored !== null);
        return array_merge(
            $this->legacyData->of($stored),
            ['fileTime' => $game->fileTime, 'start' => $game->start, 'end' => $game->end],
        );
    }

    /**
     * @param  string  $code
     * @return ResponseInterface
     * @throws Throwable
     */
    public function recalcSkill(string $code = ''): ResponseInterface {
        $game = $this->getGameFromCode($code);
        if ($game instanceof ErrorResponse) {
            return $this->respond($game, $game->type->httpCode());
        }

        if ($this->commandBus->dispatch(new RecalculateSkillsCommand($game))) {
            return $this->respond(new SuccessResponse('Skills recalculated'));
        }

        return $this->respond(new ErrorResponse('Skills recalculation failed', ErrorType::INTERNAL), 500);
    }

    /**
     * @param  string  $code
     * @param  Request  $request
     *
     * @return ResponseInterface
     * @throws GameModeNotFoundException
     * @throws JsonException
     * @throws Throwable
     */
    public function changeGameMode(string $code, Request $request): ResponseInterface {
        $game = $this->getGameFromCode($code);
        if ($game instanceof ErrorResponse) {
            return $this->respond($game, $game->type->httpCode());
        }

        // Find game mode
        $gameModeId = (int) $request->getPost('mode', 0);
        if ($gameModeId < 1) {
            return $this->respond(new ErrorResponse('Invalid game mode ID', ErrorType::VALIDATION), 400);
        }
        $gameMode = GameModeFactory::getById($gameModeId, ['system' => $game::SYSTEM]);
        if ( ! isset($gameMode)) {
            return $this->respond(new ErrorResponse('Game mode not found', ErrorType::NOT_FOUND), 404);
        }

        $response = $this->commandBus->dispatch(new AssignGameModeCommand($game, $gameMode));

        if ( ! $response->success) {
            $errorType = $response->exception !== null ? ErrorType::INTERNAL : ErrorType::VALIDATION;
            $this->respond(
                new ErrorResponse(
                    $response->message ?? 'error',
                    $errorType,
                    exception: $response->exception,
                ),
                $errorType === ErrorType::INTERNAL ? 500 : 400,
            );
        }

        return $this->respond(new SuccessResponse('Game mode changed'));
    }

    /**
     * @param  string  $code
     *
     * @return ResponseInterface
     * @throws Throwable
     */
    public function recalcScores(string $code): ResponseInterface {
        $game = $this->getGameFromCode($code);
        if ($game instanceof ErrorResponse) {
            return $this->respond($game, $game->type->httpCode());
        }

        if ($this->commandBus->dispatch(new RecalculateScoresCommand($game))) {
            return $this->respond(new SuccessResponse('Scores recalculated'));
        }

        return $this->respond(new ErrorResponse('Scores recalculation failed', ErrorType::INTERNAL), 500);
    }
}
