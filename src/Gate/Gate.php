<?php

declare(strict_types=1);

namespace App\Gate;

use App\Agent\Live\LiveGames;
use App\Agent\Live\LiveGameView;
use App\Core\App;
use App\Core\Info;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Application\View\GameView;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\Game;
use App\Gate\Logic\CustomEventDto;
use App\Gate\Logic\ScreenTriggerType;
use App\Gate\Models\GateType;
use App\Gate\Screens\DayStats\GeneralStatsScreen;
use App\Gate\Screens\GateScreen;
use App\Gate\Screens\LiveGameScreen;
use App\Gate\Screens\ReloadTimerInterface;
use App\Gate\Screens\WithSettings;
use DateTimeImmutable;
use Dibi\Row;
use Lsr\Core\Config;
use Lsr\Core\Constants;
use Lsr\ObjectValidation\Exceptions\ValidationException;
use Throwable;

/**
 * Gate service for getting gate screens.
 */
class Gate
{
    public const string MANUAL_RESULTS_GAME_META = 'manual-gate';
    public const int RESULTS_TIME = 120; // 2 minutes

    private ?int $tmpResultsTime = null;

    public function __construct(
        private readonly Config             $config,
        private readonly LiveGames          $liveGames,
        private readonly UnifiedGamesSwitch $unified,
        private readonly GateGames          $games,
    ) {
    }

    /**
     * Get an active screen for set gate and system.
     *
     * On a gate with a live game screen the live feed comes before the imported games: a game being played, or one that
     * is over and waits for its results, takes the `game playing` trigger. A custom event and results set by hand come
     * before the live feed, and on a gate of more than one system so does another game loaded or running, before one
     * that only waits.
     *
     * @param  GateType  $gate
     * @param  string  $system  Either a system name or 'all'
     *
     * @return GateScreen The first valid screen
     * @throws Throwable
     * @throws ValidationException
     */
    public function getCurrentScreen(GateType $gate, string $system = 'all'): GateScreen {
        $screens = $gate->screens;

        /** @var CustomEventDto|null $customEvent */
        $customEvent = Info::get('gate-event', useCache: false);

        $activeGateType = ScreenTriggerType::DEFAULT;

        $game = $this->getActiveGame($system);
        if (isset($customEvent) && $customEvent->time > time()) {
            $activeGateType = ScreenTriggerType::CUSTOM;
        } elseif (isset($game)) {
            $isManual = $game->getMeta()[$this::MANUAL_RESULTS_GAME_META] ?? false;
            $activeGateType = match (true) {
                $isManual => ScreenTriggerType::RESULTS_MANUAL,
                $game->isFinished() => ScreenTriggerType::GAME_ENDED,
                $game->isStarted() => ScreenTriggerType::GAME_PLAYING,
                default => ScreenTriggerType::GAME_LOADED,
            };
        }

        $systems = [$system];
        if ($system === 'all') {
            $systems = GameFactory::getSupportedSystems();
        }

        if (
            $activeGateType !== ScreenTriggerType::CUSTOM
            && $activeGateType !== ScreenTriggerType::RESULTS_MANUAL
            && $this->hasLiveScreen($gate)
        ) {
            $live = $this->liveGames->current(array_values($systems));
            if ($live !== null && $this->liveHasTheGate($live, $game, array_values($systems))) {
                $activeGateType = ScreenTriggerType::GAME_PLAYING;
                // The results of the game before are not the game being played.
                if ($game?->isFinished()) {
                    $game = null;
                }
            }
        }

        $defaultScreen = null;

        foreach ($screens as $screenModel) {
            if (
                $screenModel->trigger === $activeGateType
                && (
                    (
                        $activeGateType === ScreenTriggerType::CUSTOM
                  && $screenModel->triggerValue === $customEvent?->event
                    )
                || $activeGateType !== ScreenTriggerType::CUSTOM
                )
            ) {
                $screen = $screenModel->getScreen();
                if ($screen === null) {
                    continue;
                }
                // A reload time belongs to one showing of the screen.
                $screen->setReloadTime(null)->setGame($game)->setSystems($systems);

                if ($activeGateType === ScreenTriggerType::CUSTOM) {
                    $screen->setTriggerEvent($customEvent);
                    if ($screen instanceof ReloadTimerInterface && isset($customEvent)) {
                        $screen->setReloadTime(time() - $customEvent->time);
                    }
                }

                $settings = $screenModel->getSettings();
                if (isset($settings) && $screen instanceof WithSettings) {
                    $screen->setSettings($settings);
                }

                if ($screen->isActive()) {
                    return $screen;
                }
            } else {
                if ($screenModel->trigger === ScreenTriggerType::DEFAULT) {
                    $screen = $screenModel->getScreen();
                    if ($screen === null) {
                        continue;
                    }
                    $screen->setReloadTime(null)->setGame($game)->setSystems($systems);
                    $settings = $screenModel->getSettings();
                    if (isset($settings) && method_exists($screen, 'setSettings')) {
                        $screen->setSettings($settings);
                    }
                    if ($screen->isConfigured()) {
                        $defaultScreen = $screen;
                    }
                }
            }
        }

        // No active screen was found - use default if possible
        if (isset($defaultScreen)) {
            return $defaultScreen;
        }

        // Nothing of this gate can be shown (its only screen needs a game, cameras or screens of a timer): the default
        // gate takes its place, and when that is this one, the statistics of the day.
        $defaultGate = $gate->slug === 'default' ? null : GateType::getBySlug('default');
        if ($defaultGate !== null) {
            return $this->getCurrentScreen($defaultGate, $system);
        }
        $statistics = App::getService(GeneralStatsScreen::getDiKey());
        assert($statistics instanceof GeneralStatsScreen);
        return $statistics
            ->setTrigger(ScreenTriggerType::DEFAULT)
            ->setReloadTime(null)
            ->setGame($game)
            ->setSystems($systems);
    }

    private function hasLiveScreen(GateType $gate): bool {
        // Not `getScreen()`: that sets the model's trigger on the screen service, which all gates share.
        foreach ($gate->screens as $screenModel) {
            if (
                ($screenModel->trigger === ScreenTriggerType::GAME_PLAYING || $screenModel->trigger === ScreenTriggerType::DEFAULT)
                && $screenModel->screenSerialized === LiveGameScreen::getDiKey()
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the live game goes before what LAC knows of the games: it is being played and the agent is heard from, or
     * it is over and its results are not in.
     *
     * @param list<string> $systems
     * @phpstan-ignore missingType.generics
     */
    private function liveHasTheGate(LiveGameView $live, Game|GameView|null $game, array $systems): bool {
        if ( ! $live->awaitingResults && ($live->phase !== 'playing' || $live->interrupted)) {
            return false;
        }
        if ($game === null) {
            return true;
        }
        // Its own result file, imported or still being written.
        if (
            $game::SYSTEM === $live->systemType
            && pathinfo((string) $game->resultsFile, PATHINFO_FILENAME) === pathinfo((string) $live->game, PATHINFO_FILENAME)
        ) {
            return ! $game->isFinished();
        }
        // Results of a game before give way, and so does anything to a game being played. Another game loaded or running
        // is the next one of a single system; with more of them it may be another's, which an ended game must not hide.
        return $game->isFinished() || $live->phase === 'playing' || $this->liveGames->systemCount($systems) < 2;
    }

    /**
     * Get current active game for system
     *
     * @param  string  $system
     *
     * @return Game|GameView|null A view with the switch to the unified tables on, except for a game only in the console's
     *                            state
     * @throws Throwable
     * @phpstan-ignore missingType.generics
     */
    public function getActiveGame(string $system = 'all'): Game|GameView|null {
        $systems = [$system];
        if ($system === 'all') {
            $systems = GameFactory::getSupportedSystems();
        }
        if ($this->unified->enabled) {
            return $this->getActiveUnifiedGame(array_values($systems));
        }

        $now = time();
        $maxGame = null;
        $maxTime = 0;

        $test = Info::get('gate-game', useCache: false);
        /** @var int $gateTime */
        $gateTime = Info::get('gate-time', $now, useCache: false);
        if ($test instanceof Game && ($now - $gateTime) <= $this->getTmpResultsTime()) {
            // Set the correct (fake) end time
            $test->end = (new DateTimeImmutable())->setTimestamp($gateTime);
            $test->setMetaValue($this::MANUAL_RESULTS_GAME_META, true);
            return $test;
        }

        foreach ($systems as $checkSystem) {
            $startedSystem = Info::get($checkSystem . '-game-started', useCache: false);
            if (
                $startedSystem instanceof Game && $startedSystem->isStarted() && $startedSystem->start->getTimestamp() > $maxTime
            ) {
                $maxGame = $startedSystem;
                $maxTime = $startedSystem->start->getTimestamp();
            }

            $loadedSystem = Info::get($checkSystem . '-game-loaded', useCache: false);
            if ($loadedSystem instanceof Game && $loadedSystem->fileTime?->getTimestamp() > $maxTime) {
                $maxGame = $loadedSystem;
                $maxTime = $loadedSystem->fileTime->getTimestamp();
            }
        }

        $query = $system === 'all' ? GameFactory::queryGames(true) : GameFactory::queryGamesSystem($system, true);
        /** @var null|Row $row */
        $row = $query->where('end > %dt', ($maxTime - self::RESULTS_TIME))->orderBy('end')->desc()->fetch();
        if (isset($row) && ($row->end?->getTimestamp() + self::RESULTS_TIME) > $maxTime) {
            $maxGame = GameFactory::getById($row->id_game, ['system' => $row->system]);
        }

        return $maxGame;
    }

    /**
     * {@see self::getActiveGame()} over the unified tables: the same order of precedence.
     *
     * @param list<string> $systems
     *
     * @throws Throwable
     * @phpstan-ignore missingType.generics
     */
    private function getActiveUnifiedGame(array $systems): Game|GameView|null {
        $now = time();
        $maxGame = null;
        $maxTime = 0;

        $manual = $this->games->read('gate-game');
        /** @var int $gateTime */
        $gateTime = Info::get('gate-time', $now, useCache: false);
        if ($manual !== null && ($now - $gateTime) <= $this->getTmpResultsTime()) {
            $game = $this->games->fromState($manual);
            if ($game !== null) {
                // Set the correct (fake) end time
                $end = (new DateTimeImmutable())->setTimestamp($gateTime);
                if ($game instanceof GameView) {
                    $game->domain->end = $end;
                } else {
                    $game->end = $end;
                }
                $game->setMetaValue($this::MANUAL_RESULTS_GAME_META, true);
                return $game;
            }
        }

        foreach ($systems as $checkSystem) {
            $startedSystem = $this->games->fromState($this->games->read($checkSystem . '-game-started'));
            if (
                $startedSystem !== null && $startedSystem->isStarted() && $startedSystem->start->getTimestamp() > $maxTime
            ) {
                $maxGame = $startedSystem;
                $maxTime = $startedSystem->start->getTimestamp();
            }

            $loadedSystem = $this->games->fromState($this->games->read($checkSystem . '-game-loaded'));
            if ($loadedSystem !== null && $loadedSystem->fileTime?->getTimestamp() > $maxTime) {
                $maxGame = $loadedSystem;
                $maxTime = $loadedSystem->fileTime->getTimestamp();
            }
        }

        return $this->games->lastFinished($systems, $maxTime - self::RESULTS_TIME) ?? $maxGame;
    }

    private function getTmpResultsTime(): int {
        $this->tmpResultsTime ??= (int) ($this->config->getConfig(
            'ENV',
        )['TMP_GAME_RESULTS_TIME'] ?? Constants::TMP_GAME_RESULTS_TIME);
        return $this->tmpResultsTime;
    }
}
