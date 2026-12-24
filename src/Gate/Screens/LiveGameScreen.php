<?php

declare(strict_types=1);

namespace App\Gate\Screens;

use App\Agent\Live\LiveGames;
use App\Agent\Live\LiveGameView;
use App\Agent\Live\LiveLabels;
use App\Gate\Settings\GateSettings;
use App\Gate\Settings\LiveGameSettings;
use Lsr\Core\Templating\Latte;
use Psr\Http\Message\ResponseInterface;

/**
 * The running game as the console reports it (LAC-91): phase, remaining time, positions and the last hits, fed by the
 * agent's live events (LAC-90). It is active only while there is a live game to show; assigned to the `game playing`
 * trigger it also takes over from older results once the next game is played, and hands over to the results screen
 * (`game ended`) when the result file is imported.
 *
 * @implements WithSettings<LiveGameSettings>
 */
class LiveGameScreen extends GateScreen implements WithSettings
{
    private LiveGameSettings $settings;

    public function __construct(Latte $latte, private readonly LiveGames $games) {
        parent::__construct($latte);
    }

    /**
     * @inheritDoc
     */
    public static function getName(): string {
        return lang('Živá hra', context: 'screens', domain: 'gate');
    }

    public static function getDescription(): string {
        return lang(
            'Obrazovka s průběhem právě hrané hry: zbývající čas, pořadí hráčů a poslední zásahy. Potřebuje agenta na herním PC. Zobrazuje se jen, dokud hra běží.',
            context: 'screens.description',
            domain: 'gate',
        );
    }

    /**
     * @inheritDoc
     */
    public static function getDiKey(): string {
        return 'gate.screens.live_game';
    }

    /**
     * @inheritDoc
     */
    public function isActive(): bool {
        return $this->currentGame() !== null;
    }

    /**
     * @inheritDoc
     */
    public function run(): ResponseInterface {
        $live = $this->currentGame();
        return $this->view(
            'gate/screens/liveGame',
            [
                // The page follows the game by itself: only another game, or other texts, ask for another screen.
                'screenHash' => $this->screenHash($live?->screenKey()),
                'live'       => $live,
                'labels'     => LiveLabels::all(),
                'addJs'      => ['gate/liveGame.js'],
                'addCss'     => ['gate/liveGame.css'],
            ],
        );
    }

    public static function getSettingsForm(): string {
        return 'gate/settings/liveGame.latte';
    }

    public static function buildSettingsFromForm(array $data): GateSettings {
        $minutes = $data['hidden-minutes'] ?? '';
        return new LiveGameSettings(
            is_numeric($minutes)
                ? max(0, min(LiveGameSettings::MAX_HIDDEN_MINUTES, (int) $minutes))
                : LiveGameSettings::DEFAULT_HIDDEN_MINUTES,
        );
    }

    public function getSettings(): LiveGameSettings {
        return $this->settings ?? new LiveGameSettings();
    }

    public function setSettings(GateSettings $settings): static {
        $this->settings = $settings;
        return $this;
    }

    private function currentGame(): ?LiveGameView {
        return $this->games->current(array_values($this->systems));
    }
}
