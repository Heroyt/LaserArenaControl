<?php

declare(strict_types=1);

namespace App\Gate\Screens;

use App\GameModels\Vest;
use App\Gate\Settings\GateSettings;
use App\Gate\Settings\VestsSettings;
use InvalidArgumentException;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Psr\Http\Message\ResponseInterface;

/**
 * @implements WithSettings<VestsSettings>
 */
class VestsScreen extends GateScreen implements WithSettings, ReloadTimerInterface
{
    use WithReloadTimer;

    private VestsSettings $settings;

    /**
     * @inheritDoc
     */
    public static function getName(): string {
        return lang('Vesty', context: 'screens', domain: 'gate');
    }

    public static function getDescription(): string {
        return lang('Obrazovka zobrazující přiřazené vesty před hrou.', context: 'screens.description', domain: 'gate');
    }

    /**
     * @inheritDoc
     */
    public static function getDiKey(): string {
        return 'gate.screens.vests';
    }

    /**
     * @inheritDoc
     */
    public static function getSettingsForm(): string {
        return 'gate/settings/vests.latte';
    }

    /**
     * @inheritDoc
     */
    public static function buildSettingsFromForm(array $data): GateSettings {
        return new VestsSettings(isset($data['time']) ? (int) $data['time'] : null);
    }

    public function getSettings(): VestsSettings {
        if ( ! isset($this->settings)) {
            $this->settings = new VestsSettings();
        }
        return $this->settings;
    }

    public function setSettings(GateSettings $settings): static {
        /** @phpstan-ignore instanceof.alwaysTrue */
        if ( ! ($settings instanceof VestsSettings)) {
            throw new InvalidArgumentException(
                '$settings must be an instance of ' . VestsSettings::class . ', ' . $settings::class . ' provided.',
            );
        }
        $this->settings = $settings;
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function run(): ResponseInterface {
        $game = $this->game;

        if ( ! isset($game)) {
            return $this->respond(new ErrorResponse('Cannot show screen without game.'), 412);
        }

        if ($this->reloadTime < 0) {
            $this->setReloadTime($this->getReloadTimer());
        }

        // Calculate current screen hash (for caching)
        $data = [];
        $vestPlayers = [];
        foreach ($game->players as $player) {
            $data[$player->vest] = $player->color . ',' . $player->name . ',' . $player->user?->getCode();
            $vestPlayers[(string) $player->vest] = $player;
        }
        ksort($data);
        // Also where the vests stand in the arena: the grid is drawn from them.
        $vests = Vest::getForSystem($game::SYSTEM);
        $positions = [];
        foreach ($vests as $vest) {
            $positions[] = [$vest->vestNum, $vest->gridCol, $vest->gridRow];
        }
        $screenHash = $this->screenHash($game::SYSTEM, $data, $positions);

        return $this
            ->view(
                'gate/screens/vests',
                [
                    'game'        => $game,
                    'screenHash'  => $screenHash,
                    'vests'       => $vests,
                    'vestPlayers' => $vestPlayers,
                    'addJs'       => ['gate/vests.js'],
                    'addCss'      => ['gate/vests.css'],
                ],
            );
    }
}
