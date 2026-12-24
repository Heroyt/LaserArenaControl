<?php

declare(strict_types=1);

namespace App\Gate\Screens;

use Psr\Http\Message\ResponseInterface;

class GameStatusScreen extends GateScreen
{
    /**
     * @inheritDoc
     */
    public static function getName(): string {
        return lang('Stav hry', context: 'screens', domain: 'gate');
    }

    /**
     * @inheritDoc
     */
    public static function getDiKey(): string {
        return 'gate.screens.game_status';
    }

    /**
     * @inheritDoc
     */
    public function run(): ResponseInterface {
        $game = $this->getGame();
        $players = [];
        foreach (($game->players ?? []) as $player) {
            $players[] = [$player->vest, $player->name, $player->color];
        }
        return $this->view(
            'gate/screens/gameStatus',
            [
                'screenHash' => $this->screenHash($game === null ? null : $game::SYSTEM, $game?->start?->getTimestamp(), $players),
                'game'       => $game,
                'addJs'      => ['gate/gameStatus.js'],
                'addCss'     => ['gate/gameStatus.css'],
            ],
        );
    }
}
