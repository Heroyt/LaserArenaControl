<?php

declare(strict_types=1);

/** @noinspection PhpToStringImplementationInspection */

/**
 * @author Tomáš Vojík <xvojik00@stud.fit.vutbr.cz>, <vojik@wboy.cz>
 */

namespace App\Services;

use App\CQRS\Commands\ImportResultFileCommand;
use App\DataObjects\Import\ResultFileImportStatus;
use App\Game\Application\Query\GameReader;
use App\Game\Application\UnifiedGamesSwitch;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\Game;
use DateTimeImmutable;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Lsr\Core\Requests\Dto\SuccessResponse;
use Lsr\Core\Requests\Enums\ErrorType;
use Lsr\CQRS\CommandBus;
use Lsr\Exceptions\FileException;
use Lsr\Lg\Results\Exception\ResultsParseException;
use Lsr\LgDomain\Game\Game as StoredGame;
use Lsr\ObjectValidation\Exceptions\ValidationException;
use Lsr\Orm\Exceptions\ModelNotFoundException;
use Throwable;

/**
 * Service for handling import of game files from controllers
 */
class ImportService
{
    public function __construct(
        private readonly ResultFileVersionFactory        $versionFactory,
        private readonly ResultFileImportStateRepository $stateRepository,
        private readonly CommandBus                      $commandBus,
        private readonly ?UnifiedGamesSwitch             $unified = null,
        private readonly ?GameReader                     $games = null,
    ) {
    }

    /**
     * The game of a code whose result file is to be read again: of the legacy tables, or of the unified ones
     * (LAC_UNIFIED_GAMES).
     *
     * @return Game<*, *>|StoredGame|null
     * @throws Throwable
     */
    public function findGame(string $code): Game|StoredGame|null {
        return $this->unified?->enabled === true ? $this->games?->byCode($code)?->game : GameFactory::getByCode($code);
    }

    /**
     * @param Game<*, *>|StoredGame $game Of {@see findGame()}
     * @throws ResultsParseException
     * @throws Throwable
     * @throws FileException
     * @throws ValidationException
     * @throws ModelNotFoundException
     */
    public function importGame(Game|StoredGame $game, string $resultsDir): SuccessResponse|ErrorResponse {
        $resultsDir = trailingSlashIt($resultsDir);

        $id = $code = null;
        /** @var array<int|string, int> $playerIds */
        $playerIds = [];
        /** @var array<int, int> $teamIds */
        $teamIds = [];

        if ($game instanceof StoredGame) {
            // The import finds it by its start, or by this code, and keeps the ids it has.
            $code = $game->code;
            $system = $game->system->value;
            $fileNumber = $game->fileNumber;
        } else {
            $id = $game->id;
            $code = $game->code;
            $system = $game::SYSTEM;
            $fileNumber = $game instanceof \App\GameModels\Game\Lasermaxx\Game ? $game->fileNumber ?? null : null;

            foreach ($game->players as $player) {
                if ($player->id !== null) {
                    $playerIds[$player->vest] = $player->id;
                }
            }

            foreach ($game->teams as $team) {
                if ($team->id !== null) {
                    $teamIds[$team->color] = $team->id;
                }
            }
        }

        $file = null;
        if ( ! empty($game->resultsFile)) {
            $resultsFile = $game->resultsFile;
            $candidates = [$resultsFile];
            if (pathinfo($resultsFile, PATHINFO_EXTENSION) === '') {
                $candidates[] = $resultsFile . '.game';
            }
            if ( ! $this->isAbsolutePath($resultsFile)) {
                $candidates[] = $resultsDir . $resultsFile;
                if (pathinfo($resultsFile, PATHINFO_EXTENSION) === '') {
                    $candidates[] = $resultsDir . $resultsFile . '.game';
                }
            }

            foreach (array_unique($candidates) as $candidate) {
                if (file_exists($candidate)) {
                    $file = $candidate;
                    break;
                }
            }
        }

        if ($file === null && ! empty($fileNumber)) {
            $pattern = $resultsDir . str_pad((string)$fileNumber, 4, '0', STR_PAD_LEFT) . '*.game';
            $files = glob($pattern);
            if (empty($files)) {
                return new ErrorResponse(
                    'Cannot find game file.',
                    type: ErrorType::NOT_FOUND,
                    values: ['path' => $pattern],
                );
            }
            if (count($files) > 1) {
                return new ErrorResponse(
                    'Found more than one suitable game file.',
                    type: ErrorType::INTERNAL,
                    values: ['path' => $pattern, 'files' => $files],
                );
            }
            $file = $files[0];
        }
        if ($file === null) {
            return new ErrorResponse(
                'Cannot get game file number.',
                type: ErrorType::NOT_FOUND,
                values: ['game' => $game instanceof StoredGame ? $game->code : $game],
            );
        }

        try {
            $version = $this->versionFactory->fromFile($file);
            $this->stateRepository->saveSeen(
                $version,
                $system,
                ResultFileImportStatus::QUEUED,
                new DateTimeImmutable(),
            );

            $result = $this->commandBus->dispatch(
                new ImportResultFileCommand(
                    path: $version->path,
                    pathHash: $version->pathHash,
                    system: $system,
                    mtime: $version->mtime,
                    size: $version->size,
                    contentHash: $version->contentHash,
                    version: $version->version,
                    force: true,
                    preserveGameId: $id,
                    preserveGameCode: $code,
                    preservePlayerIdsByVest: $playerIds,
                    preserveTeamIdsByColor: $teamIds,
                ),
            );
        } catch (Throwable $e) {
            return new ErrorResponse('Error while parsing game file.', type: ErrorType::INTERNAL, exception: $e);
        }

        if ($result->status === ResultFileImportStatus::IMPORTED) {
            return new SuccessResponse(values: ['import' => $result]);
        }

        return new ErrorResponse(
            $result->error ?? $result->event ?? 'Game was not imported.',
            type: $result->status === ResultFileImportStatus::FAILED ? ErrorType::INTERNAL : ErrorType::VALIDATION,
            values: ['import' => $result],
        );
    }

    private function isAbsolutePath(string $path): bool {
        return str_starts_with($path, DIRECTORY_SEPARATOR)
            || preg_match('/^[a-z]:[\/\\\\]/i', $path) === 1;
    }
}
