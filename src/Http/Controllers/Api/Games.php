<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\CQRS\Commands\SetGameGroupCommand;
use App\CQRS\Queries\Games\GameListQuery;
use App\CQRS\Queries\Games\GameRowListQuery;
use App\DataObjects\Db\Games\MinimalGameRow;
use App\Game\Application\LegacyFormat\LegacyGameData;
use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameIndex;
use App\Game\Application\Query\GameReader;
use App\Game\Application\Query\GameRow;
use App\Game\Application\Query\GameSort;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Application\View\GameViews;
use App\Http\Controllers\WithGameCodeParam;
use App\Http\Requests\Api\Games\ListRequest;
use App\Models\GameGroup;
use App\Services\Evo5\GameSimulator;
use App\Services\GameHighlight\GameHighlightService;
use App\Services\GameSaver;
use App\Services\LaserLiga\Outbox\LaserLigaOutbox;
use App\Services\LaserLiga\StoredGameSender;
use App\Services\SyncService;
use Dibi\Exception;
use Lsr\Core\Controllers\ApiController;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Lsr\Core\Requests\Dto\SuccessResponse;
use Lsr\Core\Requests\Enums\ErrorType;
use Lsr\Core\Requests\Request;
use Lsr\Core\Requests\Validation\RequestValidationMapper;
use Lsr\CQRS\CommandBus;
use Lsr\LgDomain\Game\System;
use Lsr\Logging\Exceptions\DirectoryCreationException;
use Lsr\Orm\Exceptions\ModelNotFoundException;
use Lsr\Serializer\Mapper;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * API controller for everything game related
 */
class Games extends ApiController
{
    use WithGameCodeParam;

    public function __construct(
        private readonly GameSimulator        $gameSimulator,
        private readonly GameHighlightService $highlightService,
        private readonly CommandBus           $commandBus,
        private readonly LaserLigaOutbox      $outbox,
        private readonly UnifiedGamesSwitch   $unified,
        private readonly StoredGameSender     $sender,
        private readonly GameIndex            $games,
        private readonly GameReader           $reader,
        private readonly LegacyGameData       $gameData,
        private readonly GameViews            $views,
    ) {
    }

    public function cheat(string $code, Request $request): ResponseInterface {
        $game = $this->getGameFromCode($code);
        if ($game instanceof ErrorResponse) {
            return $this->respond($game, $game->type->httpCode());
        }

        /** @var numeric|string $player */
        $player = $request->getPost('player', 0);
        if (empty($player)) {
            return $this->respond(['error' => 'Invalid player'], 400);
        }

        $playerObj = $game->players->get((int) $player);
        if ( ! isset($playerObj)) {
            return $this->respond(['error' => 'Player not found'], 404);
        }
        assert($playerObj->team !== null);

        $enemies = [];
        if ($game->mode?->isTeam()) {
            foreach ($game->teams as $team) {
                if ($team->color === $playerObj->team->color) {
                    continue;
                }
                foreach ($team->players as $player2) {
                    $enemies[] = $player2;
                }
            }
        }

        $addHits = $request->getGet('addHits');
        if (isset($addHits) && ! empty($enemies)) {
            $hits = (int) $addHits;
            /** @phpstan-ignore assign.propertyType */
            $playerObj->hits += $hits;
            for ($i = 0; $i < $hits; $i++) {
                $enemy = $enemies[array_rand($enemies)];
            }
        }

        // TODO

        return $this->respond($game);
    }

    /**
     * @param  Request  $request
     *
     * @return ResponseInterface
     * @throws Throwable
     */
    public function syncGames(Request $request): ResponseInterface {
        $limit = (int) ($request->params['limit'] ?? 5);
        $timeout = $request->getGet('timeout');
        $timeout = isset($timeout) ? (float) $timeout : null;
        SyncService::syncGames($limit, $timeout);
        return $this->respond(['success' => true]);
    }

    /**
     *
     * @return ResponseInterface
     * @throws ModelNotFoundException
     * @throws Throwable
     */
    public function syncGame(string $code): ResponseInterface {
        if ($this->unified->enabled) {
            if ($this->reader->byCode($code) === null) {
                $error = new ErrorResponse('Game not found', ErrorType::NOT_FOUND);
                return $this->respond($error, $error->type->httpCode());
            }
            // As the sync command does: unsent until LaserLiga took it
            return $this->sender->resend($code)
                ? $this->respond(['status' => 'ok'])
                : $this->respond(['error' => 'Synchronization failed'], 500);
        }

        $game = $this->getGameFromCode($code);
        if ($game instanceof ErrorResponse) {
            return $this->respond($game, $game->type->httpCode());
        }

        if ($this->outbox->isEnabled()) {
            // Queued: saving a game marked unsent puts it into the outbox.
            $game->sync = false;
            $synced = GameSaver::save($game);
        } else {
            $synced = $game->sync();
        }

        if ( ! $synced) {
            return $this->respond(['error' => 'Synchronization failed'], 500);
        }

        return $this->respond(['status' => 'ok']);
    }

    /**
     * Get list of all games
     *
     * @throws Throwable
     * @throws Exception
     */
    public function listGames(Mapper $mapper, Request $request): ResponseInterface {
        // Map and validate request
        $requestMapper = new RequestValidationMapper($mapper);
        $requestMapper->setRequest($request);
        $filters = $requestMapper->mapQueryToObject(ListRequest::class);

        $queryClass = $filters->expand ? GameListQuery::class : GameRowListQuery::class;
        if ( ! empty($filters->orderBy) && ! in_array($filters->orderBy, $queryClass::ALLOWED_ORDER_FIELDS, true)) {
            return $this->respond(
                new ErrorResponse(
                    'Invalid orderBy field, allowed: ' . implode(', ', $queryClass::ALLOWED_ORDER_FIELDS),
                    ErrorType::VALIDATION,
                ),
                400,
            );
        }
        if ($this->unified->enabled) {
            return $this->respond($this->unifiedList($filters));
        }

        $query = new $queryClass($filters->excludeFinished, $filters->date);

        if ( ! empty($filters->limit)) {
            $query->limit($filters->limit);
        }
        if ( ! empty($filters->offset)) {
            $query->offset($filters->offset);
        }
        if ( ! empty($filters->system)) {
            $query->system($filters->system);
        }
        if ( ! empty($filters->orderBy)) {
            $query->orderBy($filters->orderBy, $filters->desc);
        }
        return $this->respond($query->get());
    }

    /**
     * Get one game's data by its code
     *
     * @param  string  $code
     * @return ResponseInterface
     */
    public function getGame(string $code): ResponseInterface {
        if ($this->unified->enabled) {
            $stored = $this->reader->byCode($code);
            if ($stored === null) {
                $error = new ErrorResponse('Game not found', ErrorType::NOT_FOUND);
                return $this->respond($error, $error->type->httpCode());
            }
            return $this->respond($this->gameData->of($stored));
        }
        $game = $this->getGameFromCode($code);
        if ($game instanceof ErrorResponse) {
            return $this->respond($game, $game->type->httpCode());
        }
        return $this->respond($game);
    }

    /**
     * The list of `GET /api/games` from the unified tables. Rows keep their keys: `id_game` is the id of the unified
     * `games` table, `code` is what identifies a game.
     *
     * @return list<mixed>
     * @throws Throwable
     */
    private function unifiedList(ListRequest $filters): array {
        $systems = null;
        if ( ! empty($filters->system)) {
            // The legacy column compared without case; a system nobody knows lists nothing
            $system = System::tryFrom(strtolower($filters->system));
            $systems = $system === null ? [] : [$system];
        }
        $filter = new GameFilter(
            systems : $systems,
            from    : $filters->date,
            to      : $filters->date,
            finished: $filters->excludeFinished,
        );
        [$sort, $descending] = match (empty($filters->orderBy) ? null : $filters->orderBy) {
            'start'   => [GameSort::Start, $filters->desc],
            'end'     => [GameSort::End, $filters->desc],
            'code'    => [GameSort::Code, $filters->desc],
            'id_game' => [GameSort::Id, $filters->desc],
            default   => [GameSort::Id, false],
        };
        $limit = $filters->limit === null || $filters->limit <= 0 ? null : $filters->limit;
        $offset = max(0, $filters->offset ?? 0);

        if ($filters->expand) {
            return $this->gameData->ofAll($this->reader->find($filter, $sort, $descending, $limit, $offset));
        }

        return array_map(static function (GameRow $row): MinimalGameRow {
            $game = new MinimalGameRow();
            $game->id_game = $row->id;
            $game->system = $row->system->value;
            $game->code = $row->code;
            $game->start = $row->start;
            $game->end = $row->end;
            return $game;
        }, $this->games->rows($filter, $sort, $descending, $limit, $offset));
    }

    /**
     * @param  Request  $request
     *
     * @return ResponseInterface
     * @throws Throwable
     */
    public function setGroup(string $code, Request $request): ResponseInterface {
        $game = $this->getGameFromCode($code);
        if ($game instanceof ErrorResponse) {
            return $this->respond($game, $game->type->httpCode());
        }

        $group = null;
        /** @var numeric|string $groupId */
        $groupId = $request->getPost('groupId', 0);
        if ($groupId > 0) {
            try {
                $group = GameGroup::get((int) $groupId);
            } catch (ModelNotFoundException | DirectoryCreationException $e) {
                return $this->respond(
                    new ErrorResponse('Group not found', ErrorType::NOT_FOUND, exception: $e),
                    404,
                );
            }
        }

        if (($values = $this->commandBus->dispatch(new SetGameGroupCommand($game, $group))) !== false) {
            return $this->respond(new SuccessResponse('Group set', values: $values));
        }
        return $this->respond(new ErrorResponse('Group set failed', ErrorType::INTERNAL), 500);
    }

    public function simulate(): ResponseInterface {
        $this->gameSimulator->simulate();
        return $this->respond(new SuccessResponse('Last loaded game was simulated'));
    }

    public function getHighlights(string $code, Request $request): ResponseInterface {
        $game = $this->unified->enabled
            ? $this->views->byCode($code) ?? new ErrorResponse('Game not found', ErrorType::NOT_FOUND)
            : $this->getGameFromCode($code);
        if ($game instanceof ErrorResponse) {
            return $this->respond($game, $game->type->httpCode());
        }

        return $this->respond(
            $this->highlightService->getHighlightsForGame(
                $game,
                ! $request->getGet('no-cache'),
            ),
        );
    }
}
