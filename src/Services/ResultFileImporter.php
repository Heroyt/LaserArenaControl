<?php

declare(strict_types=1);

namespace App\Services;

use App\Agent\Live\LiveEventIntake;
use App\Cli\Colors;
use App\Cli\Enums\ForegroundColors;
use App\Core\Info;
use App\DataObjects\Import\ResultFileImportResult;
use App\Game\Application\DomainImportShadow;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Application\UnifiedImport;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\Game;
use App\GameModels\Game\Lasermaxx\Game as LaserMaxxGame;
use DateTimeInterface;
use Dibi\Exception;
use Lsr\Caching\Cache;
use Lsr\Lg\Results\AbstractResultsParser;
use Lsr\Logging\Logger;
use Lsr\Orm\ModelRepository;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use TypeError;

readonly class ResultFileImporter
{
    public function __construct(
        private Cache               $cache,
        private ?DomainImportShadow $domainImport = null,
        private ?LiveEventIntake    $live = null,
        private ?UnifiedGamesSwitch $unified = null,
        private ?UnifiedImport      $unifiedImport = null,
    ) {
    }

    /**
     * @template G of Game
     * @param AbstractResultsParser<G> $parser
     */
    public function import(
        AbstractResultsParser $parser,
        string                $system,
        string                $file,
        int                   $now,
        int                   $gameLoadedTime,
        int                   $gameStartedTime,
        Logger                $logger,
        ?OutputInterface      $output = null,
    ): ResultFileImportResult {
        $game = $this->parse($parser, $system, $file, $logger);

        return $this->importParsed($game, $system, $file, $now, $gameLoadedTime, $gameStartedTime, $logger, $output);
    }

    /** @phpstan-ignore-next-line missingType.generics */
    public function parse(
        AbstractResultsParser $parser,
        string                $system,
        string                $file,
        Logger                $logger,
    ): Game {
        $logger->debug('Preparing parser for file', ['file' => $file, 'system' => $system]);
        $this->forgetLoadedModels();
        $parser->setFile($file);
        $logger->debug('Starting parser->parse()', ['file' => $file, 'system' => $system]);
        try {
            $game = $parser->parse();
        } catch (TypeError $e) {
            if ( ! $this->isOrmModelConfigCacheError($e)) {
                throw $e;
            }
            $this->clearOrmModelConfigCache($logger);
            $parser->setFile($file);
            $game = $parser->parse();
        }
        if ( ! $game instanceof Game) {
            throw new RuntimeException('Parsed result is not an application game model.');
        }
        $logger->debug(
            'Finished parser->parse()',
            [
                'file' => $file,
                'system' => $system,
                'code' => $this->getGameCode($game),
                'finished' => $game->isFinished(),
            ],
        );

        return $game;
    }

    /** @phpstan-ignore-next-line missingType.generics */
    public function parseContent(
        AbstractResultsParser $parser,
        string                $system,
        string                $file,
        string                $content,
        int                   $mtime,
        Logger                $logger,
    ): Game {
        $logger->debug('Preparing parser for inline file content', ['file' => $file, 'system' => $system]);
        $this->forgetLoadedModels();

        $parser->setSource($file, $content, $mtime);
        $logger->debug('Starting parser->parse() from inline content', ['file' => $file, 'system' => $system]);
        try {
            $game = $parser->parse();
        } catch (TypeError $e) {
            if ( ! $this->isOrmModelConfigCacheError($e)) {
                throw $e;
            }
            $this->clearOrmModelConfigCache($logger);
            $parser->setSource($file, $content, $mtime);
            $game = $parser->parse();
        }

        if ( ! $game instanceof Game) {
            throw new RuntimeException('Parsed result is not an application game model.');
        }
        $logger->debug(
            'Finished parser->parse() from inline content',
            [
                'file' => $file,
                'system' => $system,
                'code' => $this->getGameCode($game),
                'finished' => $game->isFinished(),
            ],
        );

        return $game;
    }

    /**
     * When the game-over time of a final result ends, null while the result is not final: the console has written the
     * start, the end of play and the download of the scores. The game counts as finished only after this time, see
     * {@see Game::isFinished()}; a file that is final earlier does not change anymore and must be read again then.
     *
     * @template G of Game
     * @param G $game
     */
    public static function gameOverAt(Game $game): ?int {
        return $game->start === null || $game->end === null || $game->importTime === null
            ? null
            : $game->end->getTimestamp() + ($game->timing->after ?? 0);
    }

    /**
     * @template G of Game
     * @param G $game
     */
    public function importParsed(
        Game             $game,
        string           $system,
        string           $file,
        int              $now,
        int              $gameLoadedTime,
        int              $gameStartedTime,
        Logger           $logger,
        ?OutputInterface $output = null,
    ): ResultFileImportResult {
        $isStarted = $game->isStarted();
        $isFreshLoaded = isset($game->fileTime) && ($now - $game->fileTime->getTimestamp()) <= $gameLoadedTime;
        $isRecentlyStarted = $game->start !== null && ($now - $game->start->getTimestamp()) <= $gameStartedTime;

        $gameOverAt = self::gameOverAt($game);
        $isGameOverPending = $gameOverAt !== null && $now <= $gameOverAt;

        if ($isGameOverPending || ! $game->isFinished()) {
            $logger->debug('Game is not finished');
            $output?->writeln('Game is not finished');
            $debugPayload = json_encode([
                'filetime' => $this->formatDate($game->fileTime),
                'start' => $this->formatDate($game->start),
                'end' => $this->formatDate($game->end),
                'importTime' => $this->formatDate($game->importTime),
                'now' => date('c', $now),
            ]);
            $output?->writeln(
                $debugPayload === false ? '' : $debugPayload,
                OutputInterface::VERBOSITY_VERBOSE,
            );

            // A final result waiting for its game-over time is never dropped, however old its start or file are.
            if ($isGameOverPending || ($isStarted && $isRecentlyStarted)) {
                $logger->debug('Game is started');
                $output?->writeln('Game is started');
                return ResultFileImportResult::unfinished($game, 'game-started');
            }

            if ($isFreshLoaded) {
                $logger->debug('Game is loaded');
                $output?->writeln('Game is loaded');
                return ResultFileImportResult::unfinished($game, 'game-loaded');
            }

            return ResultFileImportResult::skipped($game);
        }

        $null = true;
        foreach ($game->players as $player) {
            if ($player->score !== 0 || $player->shots !== 0) {
                $null = false;
                break;
            }
        }
        if ($null) {
            $logger->warning('Game is empty');
            $output?->writeln('Game is empty');
            // The game ended even though nobody played it (D-105), so it is no longer the running game.
            $this->clearEndedGameState($game, $system, $logger);
            return ResultFileImportResult::empty($game);
        }

        $logger->debug(
            'Starting game save from import loop',
            ['file' => $file, 'system' => $system, 'code' => $this->getGameCode($game)],
        );
        // The one place of the import where the legacy tables and the unified ones part (LAC_UNIFIED_GAMES).
        $unified = $this->unified?->enabled === true;
        if ($unified) {
            if ( ! $game instanceof LaserMaxxGame || $this->unifiedImport === null) {
                throw new RuntimeException('No import into the unified tables for a game of ' . $system . '.');
            }
            $this->unifiedImport->store($game);
        } elseif ( ! GameSaver::save($game)) {
            $logger->error('Failed saving game into DB. ' . $file);
            $output?->writeln(
                Colors::color(ForegroundColors::RED) .
                'Failed saving game into DB' .
                Colors::reset(),
            );
            return ResultFileImportResult::saveFailed($game);
        }
        $logger->debug(
            'Finished game save from import loop',
            ['file' => $file, 'system' => $system, 'code' => $this->getGameCode($game)],
        );
        if ( ! $unified) {
            $this->domainImport?->run($game);
        }

        $this->clearImportedGameState($game, $system, $logger);

        $gameModel = $unified ? null : GameFactory::getById($game->id ?? 0, ['system' => $system]);
        return ResultFileImportResult::imported($gameModel ?? $game);
    }

    /**
     * Tell the live screens that the results of the game are settled: imported, or there are none.
     *
     * @template G of Game
     * @param G $game
     */
    private function endLiveWait(Game $game, string $system, ?Logger $logger): void {
        if ($game->resultsFile === null) {
            return;
        }
        try {
            $this->live?->resultsImported($system, $game->resultsFile, $game->start);
        } catch (Throwable $e) {
            // The live screens then wait out their set time: no reason to fail the import.
            $logger?->warning(
                'Failed to tell the live screens of the imported results',
                ['file' => $game->resultsFile, 'exception' => $e->getMessage()],
            );
        }
    }

    private function formatDate(?DateTimeInterface $date): ?string {
        return $date?->format('c');
    }

    /** @phpstan-ignore-next-line missingType.generics */
    private function getGameCode(Game $game): ?string {
        return $game->code ?? null;
    }

    /**
     * The parser looks up what a file names by its number: the group, the music, the table, the tournament. The ORM keeps
     * the empty model of one it did not find and returns it to the next file of the same process, as it does with one
     * deleted meanwhile: the game then points at something that is not there and cannot be saved. Without the loaded
     * models every lookup asks the database again.
     */
    private function forgetLoadedModels(): void {
        ModelRepository::clearInstances();
    }

    private function isOrmModelConfigCacheError(TypeError $e): bool {
        return str_contains($e->getMessage(), 'getModelConfig()')
            && str_contains($e->getMessage(), 'ModelConfig')
            && str_contains($e->getMessage(), 'int returned');
    }

    private function clearOrmModelConfigCache(Logger $logger): void {
        ModelRepository::$modelConfig = [];

        $files = glob(TMP_DIR . 'models/*');
        if ($files === false) {
            $logger->warning('Failed to list ORM model config cache files for import retry.');
            return;
        }

        $removed = 0;
        foreach ($files as $file) {
            if (is_file($file) && unlink($file)) {
                $removed++;
            }
        }

        $logger->warning(
            'Cleared stale ORM model config cache after parser failure; retrying result import parse.',
            ['removedFiles' => $removed],
        );
    }

    /**
     * A finished game that is not saved (empty, nobody shot) still ends the running game: forget it as the loaded
     * and the started game of its system, when it is that game.
     *
     * @template G of Game
     * @param G $game
     */
    public function clearEndedGameState(Game $game, string $system, ?Logger $logger = null): void {
        if ($game->resultsFile === null) {
            return;
        }
        // There will be no results to wait for.
        $this->endLiveWait($game, $system, $logger);
        foreach (['-game-started', '-game-loaded'] as $suffix) {
            $key = $system . $suffix;
            $runningGame = Info::get($key);
            if ( ! $runningGame instanceof Game || $game->resultsFile !== $runningGame->resultsFile) {
                continue;
            }
            try {
                Info::set($key, null);
            } catch (Exception $e) {
                $logger?->error(
                    'Failed to clear running game state after an empty game',
                    ['key' => $key, 'exception' => $e->getMessage()],
                );
            }
        }
    }

    /**
     * @template G of Game
     * @param G $game
     */
    public function clearImportedGameState(Game $game, string $system, ?Logger $logger = null): void {
        $game::clearModelCache();
        if ($game->start !== null) {
            $this->cache->clean([$this->cache::Tags => ['games/' . $game->start->format('Y-m-d')]]);
        }

        $this->endLiveWait($game, $system, $logger);

        $startedGame = Info::get($system . '-game-started');
        if ($startedGame instanceof Game && $game->resultsFile === $startedGame->resultsFile) {
            try {
                Info::set($system . '-game-started', null);
            } catch (Exception $e) {
                $logger?->error(
                    'Failed to clear started game state after import',
                    ['key' => $system . '-game-started', 'exception' => $e->getMessage()],
                );
            }
        }
    }
}
