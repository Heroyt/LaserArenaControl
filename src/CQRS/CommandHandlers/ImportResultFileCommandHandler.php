<?php

declare(strict_types=1);

namespace App\CQRS\CommandHandlers;

use App\Agent\Timeline\GameTimelines;
use App\Core\App;
use App\Core\Telemetry\Telemetry;
use App\CQRS\Commands\ImportResultFileCommand;
use App\DataObjects\Import\ImportResultFileCommandResult;
use App\DataObjects\Import\ResultFileImportResult;
use App\DataObjects\Import\ResultFileImportState;
use App\DataObjects\Import\ResultFileImportStatus;
use App\DataObjects\Import\ResultFileVersion;
use App\DataObjects\Import\ResultGameStatus;
use App\GameModels\Game\Game;
use App\Models\SystemType;
use App\Packs\PackIntake;
use App\Services\ResultFileImporter;
use App\Services\ResultFileImportFinalizer;
use App\Services\ResultFileImportStateRepository;
use App\Services\ResultFileRewriteCheck;
use App\Services\ResultFileVersionFactory;
use App\Tools\ResultParsing\Evo5\ResultsParser as Evo5ResultsParser;
use App\Tools\ResultParsing\Evo6\ResultsParser as Evo6ResultsParser;
use DateTimeImmutable;
use Lsr\Core\Config;
use Lsr\CQRS\CommandHandlerInterface;
use Lsr\CQRS\CommandInterface;
use Lsr\Lg\Results\AbstractResultsParser;
use Lsr\Logging\Logger;
use Nette\DI\MissingServiceException;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Spiral\RoadRunner\Metrics\Metrics;
use Symfony\Component\Lock\LockFactory;
use Throwable;

readonly class ImportResultFileCommandHandler implements CommandHandlerInterface
{
    private const int IMPORT_LOCK_TTL_SECONDS = 60;
    private const int IMPORT_LOCK_TTL_MARGIN_SECONDS = 30;
    private const string EVENT_CLOCK_UNSET = 'clock-2000';
    private const string EVENT_PLAYERS_MISSING = 'players-missing';
    private int $gameLoadedTime;
    private int $gameStartedTime;

    public function __construct(
        private ResultFileImportStateRepository $stateRepository,
        private ResultFileVersionFactory        $versionFactory,
        private ResultFileImporter              $importer,
        private ResultFileImportFinalizer       $finalizer,
        private ResultFileRewriteCheck          $rewriteCheck,
        private LockFactory                     $lockFactory,
        private Metrics $metrics,
        private ClockInterface $clock,
        Config                                  $config,
        private ?GameTimelines                  $timelines = null,
        private ?PackIntake                     $packs = null,
    ) {
        $this->gameLoadedTime = (int)($config->getConfig('ENV')['GAME_LOADED_TIME'] ?? 300);
        $this->gameStartedTime = (int)($config->getConfig('ENV')['GAME_STARTED_TIME'] ?? 1800);
    }

    /**
     * @param ImportResultFileCommand $command
     */
    public function handle(CommandInterface $command): ImportResultFileCommandResult {
        $version = $command->toVersion();
        $logger = Telemetry::logger(LOG_DIR . 'results/', 'import-command');
        $startedAt = microtime(true);
        $lock = $this->lockFactory->createLock(
            'result-file-import-' . $command->pathHash,
            ttl: $this->getImportLockTtl($command->timeoutSeconds),
        );

        if ( ! $lock->acquire(false)) {
            return $this->recordMetrics(
                $command,
                new ImportResultFileCommandResult(
                    $command->path,
                    $command->version,
                    ResultFileImportStatus::SKIPPED,
                    event: 'locked',
                ),
                $startedAt,
            );
        }

        try {
            $state = $this->stateRepository->findByPathHash($command->pathHash);
            if ($state === null || $state->seenVersion !== $command->version) {
                return $this->recordMetrics($command, $this->stale($command, 'stale', $state), $startedAt);
            }

            if ( ! $command->force && $state->processedVersion === $command->version) {
                return $this->recordMetrics(
                    $command,
                    new ImportResultFileCommandResult(
                        $command->path,
                        $command->version,
                        ResultFileImportStatus::SKIPPED,
                        event: 'already-processed',
                    ),
                    $startedAt,
                );
            }

            if ($command->content !== null) {
                $payloadError = $this->validateInlineContent($command);
                if ($payloadError !== null) {
                    $this->stateRepository->markFailed($version, $payloadError);
                    return $this->recordMetrics(
                        $command,
                        new ImportResultFileCommandResult(
                            $command->path,
                            $command->version,
                            ResultFileImportStatus::FAILED,
                            error: $payloadError,
                        ),
                        $startedAt,
                    );
                }
            } else {
                $currentVersion = $this->versionFactory->fromFile($command->path);
                if ($currentVersion->version !== $command->version) {
                    return $this->recordMetrics($command, $this->stale($command, 'changed-on-disk'), $startedAt);
                }
            }

            $this->guardTimeout($startedAt, $command->timeoutSeconds);
            if ( ! $this->stateRepository->markProcessing($version, $this->clock->now())) {
                return $this->recordMetrics($command, $this->stale($command, 'stale'), $startedAt);
            }

            $lock->refresh($this->getImportLockTtl($command->timeoutSeconds));
            $parser = $this->getParser($command->system);
            if (
                $command->content === null
                    ? ! $parser::checkFile($command->path)
                    : ! $parser::checkFile($command->path, $command->content)
            ) {
                $this->stateRepository->markFailed($version, 'Game file cannot be parsed: ' . $command->path);
                return $this->recordMetrics(
                    $command,
                    new ImportResultFileCommandResult(
                        $command->path,
                        $command->version,
                        ResultFileImportStatus::FAILED,
                        error: 'Game file cannot be parsed.',
                    ),
                    $startedAt,
                );
            }

            $unsetClockStatus = $this->getUnsetClockStatus($command);
            if ($unsetClockStatus !== null) {
                $this->stateRepository->markSkipped($version, new DateTimeImmutable(), self::EVENT_CLOCK_UNSET);
                $logger->warning(
                    'Skipping result file: the console clock was not set (every GAME and TIMING date is empty or on 2000-01-01).',
                    [
                        'file' => $command->path,
                        'system' => $command->system,
                        'event' => self::EVENT_CLOCK_UNSET,
                        'loadedAt' => $unsetClockStatus->loadedAt?->format('YmdHis'),
                        'importedAt' => $unsetClockStatus->importedAt?->format('YmdHis'),
                        'playStartedAt' => $unsetClockStatus->playStartedAt?->format('YmdHis'),
                        'playEndedAt' => $unsetClockStatus->playEndedAt?->format('YmdHis'),
                        'realEndedAt' => $unsetClockStatus->realEndedAt?->format('YmdHis'),
                    ],
                );
                return $this->recordMetrics(
                    $command,
                    new ImportResultFileCommandResult(
                        $command->path,
                        $command->version,
                        ResultFileImportStatus::SKIPPED,
                        event: self::EVENT_CLOCK_UNSET,
                    ),
                    $startedAt,
                );
            }

            $this->guardTimeout($startedAt, $command->timeoutSeconds);
            $parseStartedAt = microtime(true);
            $game = $command->content === null
                ? $this->importer->parse(
                    $parser,
                    $command->system,
                    $command->path,
                    $logger,
                )
                : $this->importer->parseContent(
                    $parser,
                    $command->system,
                    $command->path,
                    $command->content,
                    $command->mtime,
                    $logger,
                );
            $this->setMetric(
                'result_file_import_parse_time',
                (microtime(true) - $parseStartedAt) * 1000,
                [$command->system, $command->pathHash],
            );
            $this->guardTimeout($startedAt, $command->timeoutSeconds);
            $this->preserveParsedGameIdentity($game, $command);

            $state = $this->stateRepository->findByPathHash($command->pathHash);
            if ($state === null || $state->seenVersion !== $command->version) {
                return $this->recordMetrics($command, $this->stale($command, 'stale-after-import', $state), $startedAt);
            }

            $lost = $command->force || ! $game->isFinished()
                ? []
                : $this->rewriteCheck->lostVests(
                    $game,
                    $command->system,
                    static fn (): string => $command->content ?? (string) file_get_contents($command->path),
                );
            if ($lost !== []) {
                return $this->recordMetrics($command, $this->keepImported($command, $version, $lost, $logger), $startedAt);
            }

            $lock->refresh($this->getImportLockTtl($command->timeoutSeconds));
            $saveStartedAt = microtime(true);
            $result = $this->importer->importParsed(
                $game,
                $command->system,
                $command->path,
                $this->clock->now()->getTimestamp(),
                $this->gameLoadedTime,
                $this->gameStartedTime,
                $logger,
            );
            $this->setMetric(
                'result_file_import_save_time',
                (microtime(true) - $saveStartedAt) * 1000,
                [$command->system, $command->pathHash],
            );
            $this->guardTimeout($startedAt, $command->timeoutSeconds);

            if ($result->imported && $result->game !== null) {
                $this->recordPacks($command, $result->game, $logger);
            }

            $lock->refresh($this->getImportLockTtl($command->timeoutSeconds));
            return $this->recordMetrics($command, $this->complete($command, $result, $logger), $startedAt);
        } catch (Throwable $e) {
            try {
                $this->stateRepository->markFailed($version, $e->getMessage());
            } catch (Throwable) {
            }
            $logger->exception($e);
            return $this->recordMetrics(
                $command,
                new ImportResultFileCommandResult(
                    $command->path,
                    $command->version,
                    ResultFileImportStatus::FAILED,
                    error: $e->getMessage(),
                ),
                $startedAt,
            );
        } finally {
            $lock->release();
        }
    }

    /**
     * Which packs of the imported game sent no results. A failure here never fails the import.
     *
     * @phpstan-ignore missingType.generics
     */
    private function recordPacks(ImportResultFileCommand $command, Game $game, Logger $logger): void {
        $type = SystemType::tryFrom($command->system);
        $playedAt = $game->end ?? $game->importTime ?? null;
        if ($this->packs === null || $type === null || $game->start === null || $playedAt === null) {
            return;
        }
        try {
            $content = $command->content ?? (string) file_get_contents($command->path);
            // The console may have rewritten the file since it was parsed: that version is imported by itself.
            if ($command->content === null && hash('sha256', $content) !== $command->contentHash) {
                return;
            }
            $vests = $game->getMeta()['vests'] ?? [];
            $this->packs->results(
                $type,
                $command->path,
                $content,
                $game->code,
                $game->start,
                $playedAt,
                is_array($vests) ? $vests : [],
            );
        } catch (Throwable $e) {
            $logger->warning('Failed to record the packs of the game', ['game' => $game->code]);
            $logger->exception($e);
        }
    }

    /**
     * The status of an EVO-5 or EVO-6 file whose console clock was not set, or null for any other file.
     *
     * @see ResultGameStatus::hasUnsetClock()
     */
    private function getUnsetClockStatus(ImportResultFileCommand $command): ?ResultGameStatus {
        $status = match ($command->system) {
            Evo5ResultsParser::SYSTEM => Evo5ResultsParser::readStatus($command->path, $command->content),
            Evo6ResultsParser::SYSTEM => Evo6ResultsParser::readStatus($command->path, $command->content),
            default => null,
        };

        return $status?->hasUnsetClock() ? $status : null;
    }

    /**
     * A version that only lost results of the imported game is not imported; the state row says why, and the version
     * counts as processed, so it is not tried again.
     *
     * @param non-empty-list<int> $lost
     */
    private function keepImported(
        ImportResultFileCommand $command,
        ResultFileVersion       $version,
        array                   $lost,
        Logger                  $logger,
    ): ImportResultFileCommandResult {
        $reason = sprintf(
            'This version of the file lost the results of vest(s) %s that the imported game has; the shots and hits of the other vests are the same. Not imported; import it with --force to apply it.',
            implode(', ', $lost),
        );
        $this->stateRepository->markSkipped($version, new DateTimeImmutable(), self::EVENT_PLAYERS_MISSING, $reason);
        $logger->warning($reason, ['file' => $command->path, 'system' => $command->system]);

        return new ImportResultFileCommandResult(
            $command->path,
            $command->version,
            ResultFileImportStatus::SKIPPED,
            event: self::EVENT_PLAYERS_MISSING,
        );
    }

    private function stale(
        ImportResultFileCommand $command,
        string                  $event,
        ?ResultFileImportState  $state = null,
    ): ImportResultFileCommandResult {
        try {
            $this->stateRepository->markStale($command->toVersion(), new DateTimeImmutable());
        } catch (Throwable) {
        }

        return new ImportResultFileCommandResult(
            $command->path,
            $command->version,
            ResultFileImportStatus::STALE,
            event: $event,
            error: $state === null
                ? 'No import state found for path hash ' . $command->pathHash . '.'
                : 'Import state version mismatch. queued=' . $command->version .
                ' stored=' . $state->seenVersion .
                ' status=' . $state->status->value,
        );
    }

    private function guardTimeout(float $startedAt, int $timeoutSeconds): void {
        if ($timeoutSeconds > 0 && microtime(true) - $startedAt > $timeoutSeconds) {
            throw new RuntimeException('Import timed out.');
        }
    }

    private function getImportLockTtl(int $timeoutSeconds): int {
        if ($timeoutSeconds <= 0) {
            return self::IMPORT_LOCK_TTL_SECONDS;
        }

        return max(self::IMPORT_LOCK_TTL_SECONDS, $timeoutSeconds + self::IMPORT_LOCK_TTL_MARGIN_SECONDS);
    }

    private function recordMetrics(
        ImportResultFileCommand       $command,
        ImportResultFileCommandResult $result,
        float                         $startedAt,
    ): ImportResultFileCommandResult {
        $event = $result->event ?? 'none';
        $this->addMetric(
            'result_file_imports_total',
            1,
            [$command->system, $result->status->value, $event],
        );
        $this->setMetric(
            'result_file_import_time',
            (microtime(true) - $startedAt) * 1000,
            [$command->system, $result->status->value, $event, $command->pathHash],
        );

        return $result;
    }

    /**
     * @param non-empty-string $name
     * @param string[] $labels
     */
    private function addMetric(string $name, int|float $value, array $labels = []): void {
        try {
            $this->metrics->add($name, $value, $this->normalizeMetricLabels($labels));
        } catch (Throwable) {
        }
    }

    /**
     * @param non-empty-string $name
     * @param string[] $labels
     */
    private function setMetric(string $name, int|float $value, array $labels = []): void {
        try {
            $this->metrics->set($name, $value, $this->normalizeMetricLabels($labels));
        } catch (Throwable) {
        }
    }

    /**
     * @param string[] $labels
     * @return list<non-empty-string>
     */
    private function normalizeMetricLabels(array $labels): array {
        $normalized = [];
        foreach ($labels as $label) {
            $normalized[] = $label === '' ? 'unknown' : $label;
        }

        return $normalized;
    }

    private function validateInlineContent(ImportResultFileCommand $command): ?string {
        if ($command->content === null) {
            return null;
        }

        if (strlen($command->content) !== $command->size) {
            return 'Inline content size does not match queued file metadata.';
        }

        if (hash('sha256', $command->content) !== $command->contentHash) {
            return 'Inline content hash does not match queued file metadata.';
        }

        return null;
    }

    /**
     * @template T of \App\GameModels\Game\Team
     * @template P of \App\GameModels\Game\Player
     * @param Game<T,P> $game
     */
    private function preserveParsedGameIdentity(Game $game, ImportResultFileCommand $command): void {
        if ($command->preserveGameId !== null) {
            $game->id = $command->preserveGameId;
        }
        if ($command->preserveGameCode !== null) {
            $game->code = $command->preserveGameCode;
        }

        foreach ($game->players as $player) {
            if (isset($command->preservePlayerIdsByVest[$player->vest])) {
                $player->id = $command->preservePlayerIdsByVest[$player->vest];
            }
        }

        foreach ($game->teams as $team) {
            if (isset($command->preserveTeamIdsByColor[$team->color])) {
                $team->id = $command->preserveTeamIdsByColor[$team->color];
            }
        }
    }

    /** @phpstan-ignore missingType.generics */
    private function getParser(string $system): AbstractResultsParser {
        try {
            $parser = App::getService('result.parser.' . $system);
        } catch (MissingServiceException $e) {
            throw new RuntimeException('No parser for this game system (' . $system . ')', previous: $e);
        }
        if ( ! $parser instanceof AbstractResultsParser) {
            throw new RuntimeException('No parser for this game system (' . $system . ')');
        }

        return $parser;
    }

    private function complete(
        ImportResultFileCommand $command,
        ResultFileImportResult  $result,
        Logger                  $logger,
    ): ImportResultFileCommandResult {
        $version = $command->toVersion();
        $now = $this->clock->now();

        if ($result->imported && $result->game !== null) {
            $this->stateRepository->markImported($version, $now, $result->game->code);
            $this->finalizer->triggerImported(1);
            $this->finalizer->finalize([$result->game], $logger);
            // Last: the screens and the results do not wait for the events, and a game without them is a normal game
            $this->timelines?->attach($result->game, $command->path, $command->system);
            // The pack overviews read the lost results and the drop-outs: both are stored now.
            $this->packs?->announce();

            return new ImportResultFileCommandResult(
                $command->path,
                $command->version,
                ResultFileImportStatus::IMPORTED,
                gameCode: $result->game->code,
                event: 'imported',
            );
        }

        if ($result->unfinishedGame !== null) {
            $status = match ($result->unfinishedEvent) {
                'game-loaded' => ResultFileImportStatus::LOADED,
                'game-started' => ResultFileImportStatus::STARTED,
                default => ResultFileImportStatus::SKIPPED,
            };
            // A final result read before its game-over time passed stays as it is: read it again then.
            $gameOverAt = ResultFileImporter::gameOverAt($result->unfinishedGame);
            $retryAt = $gameOverAt === null ? null : $now->setTimestamp($gameOverAt + 1);
            match ($status) {
                ResultFileImportStatus::LOADED => $this->stateRepository->markLoaded($version, $now, $retryAt),
                ResultFileImportStatus::STARTED => $this->stateRepository->markStarted($version, $now, $retryAt),
                default => $this->stateRepository->markSkipped($version, $now, $result->unfinishedEvent),
            };
            $this->finalizer->triggerUnfinished($result->unfinishedGame, $result->unfinishedEvent, $logger);
            return new ImportResultFileCommandResult(
                $command->path,
                $command->version,
                $status,
                event: $result->unfinishedEvent,
            );
        }

        if ($result->saveFailed) {
            $this->stateRepository->markFailed($version, 'Failed saving game into DB.');
            return new ImportResultFileCommandResult(
                $command->path,
                $command->version,
                ResultFileImportStatus::FAILED,
                event: 'save-failed',
                error: 'Failed saving game into DB.',
            );
        }

        $event = $result->empty ? 'empty' : 'skipped';
        $this->stateRepository->markSkipped($version, $now, $event);
        if ($result->empty && $result->game !== null) {
            $this->finalizer->triggerEmpty($result->game);
        }
        return new ImportResultFileCommandResult(
            $command->path,
            $command->version,
            ResultFileImportStatus::SKIPPED,
            event: $event,
        );
    }
}
