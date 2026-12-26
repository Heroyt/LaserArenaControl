<?php

declare(strict_types=1);

namespace App\Gate\Screens\Results;

use App\Core\App;
use App\Exceptions\GameModeNotFoundException;
use App\Game\Application\View\GameView;
use App\Game\Application\View\ModeView;
use App\GameModels\Game\Game;
use App\GameModels\Game\GameModes\CustomResultsMode;
use App\Gate\Screens\GateScreen;
use App\Gate\Settings\GateSettings;
use App\Gate\Settings\ResultsSettings;
use Exception;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

class ResultsScreen extends GateScreen implements ResultsScreenInterface
{
    use WithResultsSettings;

    private ?ResultsScreenInterface $childScreen = null;

    /**
     * @inheritDoc
     */
    public static function getName(): string {
        return lang('Výsledky ze hry', context: 'screens', domain: 'gate');
    }

    public static function getDescription(): string {
        return lang(
            'Obrazovka zobrazující výsledky z her. Automaticky vybírá zobrazení podle herního módu.',
            context: 'screens.description',
            domain: 'gate',
        );
    }

    /**
     * @inheritDoc
     */
    public static function getSettingsForm(): string {
        return 'gate/settings/results.latte';
    }

    /**
     * @inheritDoc
     */
    public static function buildSettingsFromForm(array $data): GateSettings {
        return new ResultsSettings(isset($data['time']) ? (int) $data['time'] : null);
    }

    /**
     * The results screen of the game's mode is chosen for the game being set.
     *
     * @phpstan-ignore missingType.generics
     */
    public function setGame(Game|GameView|null $game): GateScreen {
        $this->childScreen = null;
        return parent::setGame($game);
    }

    public function isActive(): bool {
        $game = $this->game;
        if ( ! isset($game)) {
            return false;
        }

        try {
            return $this->getChildScreen()->isActive();
        } catch (GameModeNotFoundException) {
            return false;
        }
    }

    /**
     * Get the correct child screen based on the current Game being displayed.
     *
     * Checks the game type and game mode for custom ones.
     *
     * @pre  Game must be set.
     * @post Child screen is initialized. (Game and settings are set)
     *
     * @return ResultsScreenInterface
     * @throws GameModeNotFoundException
     */
    private function getChildScreen(): ResultsScreenInterface {
        if (isset($this->childScreen)) {
            return $this->childScreen;
        }
        $game = $this->game;

        if ( ! isset($game)) {
            throw new RuntimeException('Game must be set.');
        }

        // Check if game results should be hidden
        if ($game->getMeta()['resultsHidden'] ?? false) {
            $childScreen = App::getService('gate.screens.results.hidden');
            assert($childScreen instanceof ResultsScreenInterface && $childScreen instanceof GateScreen);
            $childScreen->setReloadTime(null)->setGame($game)->setParams($this->params);
            $this->childScreen = $childScreen;
            return $this->childScreen;
        }

        // Find correct screen based on game
        $mode = $game->mode;
        if ($mode instanceof CustomResultsMode) {
            /** @var class-string<ResultsScreenInterface&GateScreen> $screenClass */
            $screenClass = $mode->getCustomGateScreen();
            if (class_exists($screenClass)) {
                // @phpstan-ignore-next-line
                $this->childScreen = App::getService($screenClass::getDiKey());
            }
        }

        // Default to basic rankable
        /** @var 'evo5'|'evo6'|'laserforce'|string $system */
        $system = $game::SYSTEM;
        if ( ! isset($this->childScreen)) {
            $screen = match ($system) {
                'evo5', 'evo6' => App::getService('gate.screens.results.lasermaxx.rankable'),
                default => throw new Exception('Cannot find results screen for system ' . $system),
            };
            assert($screen instanceof ResultsScreenInterface);
            $this->childScreen = $screen;
        }

        assert($this->childScreen instanceof GateScreen);
        $this->childScreen->setSettings($this->getSettings())
            ->setReloadTime(null)
            ->setGame($game)
            ->setParams($this->params);

        return $this->childScreen;
    }

    /**
     * @inheritDoc
     */
    public static function getDiKey(): string {
        return 'gate.screens.results';
    }

    /**
     * @inheritDoc
     */
    public function run(): ResponseInterface {
        $game = $this->game;

        if ( ! isset($game)) {
            return $this->respond(new ErrorResponse('Cannot show screen without game.'), 412);
        }

        try {
            /** @var ResultsScreenInterface&GateScreen $screen */
            $screen = $this->getChildScreen();
        } catch (Throwable $e) {
            return $this->respond(new ErrorResponse('An error occured', exception: $e), 500);
        }

        // The header names the legacy class of the mode, also for a view of the game
        $legacyMode = $game->mode instanceof ModeView ? $game->mode->mode : $game->mode;
        return $screen->run()
            ->withAddedHeader('X-Screen', $screen::getDiKey() . ' - ' . $screen::class)
            ->withAddedHeader(
                'X-GameMode',
                $legacyMode === null ? 'Unknown' :
                    $legacyMode->getName() . ' - ' . $legacyMode::class,
            )
            ->withAddedHeader(
                'X-GameMode-CustomResults',
                $game->mode instanceof CustomResultsMode ? 'Yes' : 'No',
            );
    }
}
