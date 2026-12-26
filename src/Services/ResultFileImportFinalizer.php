<?php

declare(strict_types=1);

namespace App\Services;

use App\Cli\Colors;
use App\Cli\Enums\ForegroundColors;
use App\Core\App;
use App\Game\Application\UnifiedGamesSwitch;
use App\GameModels\Game\Game;
use App\GameModels\Game\Lasermaxx\Game as LaserMaxxGame;
use App\Services\LaserLiga\LigaApi;
use App\Services\LaserLiga\Outbox\LaserLigaOutbox;
use App\Services\LaserLiga\StoredGameSender;
use Dibi\Exception;
use Lsr\Logging\Logger;
use Lsr\ObjectValidation\Exceptions\ValidationException;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

readonly class ResultFileImportFinalizer
{
    public function __construct(
        private EventService     $eventService,
        private LigaApi          $ligaApi,
        private FeatureConfig    $featureConfig,
        private GameStateStorage $gameStateStorage,
        private LaserLigaOutbox  $outbox,
        private ?UnifiedGamesSwitch $unified = null,
        private ?StoredGameSender   $sender = null,
    ) {
    }

    public function triggerImported(int $count): void {
        if ($count > 0) {
            $this->eventService->trigger('game-imported', ['count' => $count]);
        }
    }

    /**
     * A finished game with nothing to save ended: the screens that follow the running game reload (they listen to
     * `game-imported`; `count` is 0 because no game was stored).
     *
     * @template T of \App\GameModels\Game\Team
     * @template P of \App\GameModels\Game\Player
     * @template G of Game<T,P>
     * @param G $game
     */
    public function triggerEmpty(Game $game): void {
        $this->eventService->trigger('game-imported', ['count' => 0, 'empty' => true, 'game' => $game->resultsFile]);
    }

    /**
     * @template T of \App\GameModels\Game\Team
     * @template P of \App\GameModels\Game\Player
     * @template G of Game<T,P>
     * @param G $game
     * @throws Exception
     */
    public function triggerUnfinished(
        Game             $game,
        string           $event,
        Logger           $logger,
        ?OutputInterface $output = null,
    ): void {
        if ($event !== 'game-started' && $event !== 'game-loaded') {
            $logger->warning('Skipping unknown unfinished game event.', ['event' => $event]);
            return;
        }

        $key = $game::SYSTEM . '-' . $event;
        $storedGame = $this->gameStateStorage->get($key);
        // A game of the unified tables the gate loaded again is stored by its code and load time (GateGames::reference())
        $storedAt = match (true) {
            $storedGame instanceof Game => $this->getUnfinishedGameTimestamp($storedGame, $event),
            is_array($storedGame) && is_int($storedGame['loaded'] ?? null) => $storedGame['loaded'],
            default => null,
        };
        if ($storedAt !== null && $storedAt > $this->getUnfinishedGameTimestamp($game, $event)) {
            $logger->debug(
                'Keeping newer unfinished game state.',
                [
                    'key' => $key,
                    'storedGame' => $storedGame instanceof Game ? $storedGame->resultsFile : $storedGame,
                    'game' => $game->resultsFile,
                ],
            );
            return;
        }

        $logger->debug('Setting unfinished game state.', ['key' => $key, 'game' => $game->resultsFile]);
        $output?->writeln('Setting unfinished game state: "' . $key . '" - ' . $game->resultsFile);

        $this->gameStateStorage->set($key, $game);
        $this->eventService->trigger($event, ['game' => $game->resultsFile]);
    }

    /**
     * @template T of \App\GameModels\Game\Team
     * @template P of \App\GameModels\Game\Player
     * @template G of Game<T,P>
     * @param G $game
     */
    private function getUnfinishedGameTimestamp(Game $game, string $event): int {
        if ($event === 'game-started') {
            return $game->start?->getTimestamp() ?? $game->fileTime?->getTimestamp() ?? 0;
        }

        return $game->fileTime?->getTimestamp() ?? $game->start?->getTimestamp() ?? 0;
    }

    /**
     * @template T of \App\GameModels\Game\Team
     * @template P of \App\GameModels\Game\Player
     * @template G of Game<T,P>
     * @param list<G> $finishedGames
     */
    public function finalize(array $finishedGames, Logger $logger, ?OutputInterface $output = null): void {
        if (empty($finishedGames)) {
            $logger->info('No games to synchronize to public');
            return;
        }

        // With the outbox on, saving the games has queued them already.
        $send = $this->featureConfig->isFeatureEnabled('liga') && ! $this->outbox->isEnabled();
        if ($send && $this->unified?->enabled === true) {
            $this->sendStored($finishedGames, $logger);
        } elseif ($send) {
            $gamesBySystem = [];
            foreach ($finishedGames as $finishedGame) {
                $gamesBySystem[$finishedGame::SYSTEM][] = $finishedGame;
            }

            foreach ($gamesBySystem as $system => $games) {
                if ($this->ligaApi->syncGames($system, $games)) {
                    $logger->info('Synchronized games to public.', ['system' => $system, 'count' => count($games)]);
                    foreach ($games as $finishedGame) {
                        $finishedGame->sync = true;
                        try {
                            GameSaver::save($finishedGame);
                        } catch (ValidationException $e) {
                            $output?->writeln(
                                Colors::color(ForegroundColors::RED) .
                                'Failed to save finished game after synchronization. ' . $e->getMessage() .
                                Colors::reset(),
                            );
                            $logger->warning(
                                'Failed to save finished game after synchronization',
                                ['system' => $system, 'game' => $finishedGame->code, 'exception' => $e->getMessage()],
                            );
                            $logger->exception($e);
                        }
                    }
                    continue;
                }

                $logger->warning('Failed to synchronize games to public', ['system' => $system]);
                $output?->writeln(
                    Colors::color(ForegroundColors::RED) .
                    'Failed to synchronize games to public' .
                    Colors::reset(),
                );
            }
        }

        /** @var ResultsPrecacheService $precacheService */
        $precacheService = App::getService('resultPrecache');
        $precacheService->prepareGamePrecache(
            ...array_map(static fn (Game $game): string => $game->code, $finishedGames),
        );
    }

    /**
     * Send games stored in the unified tables, with what the parser read of them, as the legacy import sends them. A
     * refused game stays unsent (`games.synced_at` empty) for the next synchronization.
     *
     * @param list<Game<*, *>> $parsed
     *
     * @throws Throwable
     */
    private function sendStored(array $parsed, Logger $logger): void {
        // The import into the unified tables takes LaserMaxx games only
        $games = array_values(array_filter($parsed, static fn (Game $game): bool => $game instanceof LaserMaxxGame));
        $codes = array_map(static fn (Game $game): string => $game->code, $games);
        if ($this->sender?->sendImported($games) === true) {
            $logger->info('Synchronized games to public.', ['codes' => $codes]);
            return;
        }
        $logger->warning('Failed to synchronize games to public', ['codes' => $codes]);
    }
}
