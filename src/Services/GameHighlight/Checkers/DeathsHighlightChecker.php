<?php

declare(strict_types=1);

namespace App\Services\GameHighlight\Checkers;

use App\DataObjects\Highlights\GameHighlight;
use App\DataObjects\Highlights\GameHighlightType;
use App\DataObjects\Highlights\HighlightCollection;
use App\Game\Application\View\Evo5GameView;
use App\Game\Application\View\Evo6GameView;
use App\Game\Application\View\PlayerView;
use App\GameModels\Game\Game;
use App\GameModels\Game\Lasermaxx\Game as LaserMaxxGame;
use App\GameModels\Game\Player;
use App\GameModels\Game\Team;
use App\Helpers\Gender;
use App\Services\GameHighlight\PlayerHighlightChecker;
use App\Services\GenderService;
use App\Services\NameInflectionService;
use Throwable;

class DeathsHighlightChecker implements PlayerHighlightChecker
{
    /**
     * @inheritDoc
     *
     * @template T of Team
     * @template G of Game
     * @template P of Player<G, T>
     *
     * @param  P  $player
     */
    public function checkPlayer(Player|PlayerView $player, HighlightCollection $highlights): void {
        $name = $player->name;
        $gender = GenderService::rankWord($name);
        try {
            if (
                property_exists($player, 'deathsOwn')
                && property_exists($player, 'deathsOther')
                && $player->deathsOwn > $player->deathsOther
                && $player->game->mode?->isTeam()
            ) {
                $highlights->add(
                    new GameHighlight(
                        GameHighlightType::DEATHS,
                        sprintf(
                            lang(
                                '%s zasáhlo více spoluhráčů, než protihráčů',
                                context: 'deaths',
                                domain: 'highlights',
                            ),
                            '@' . $name . '@<' . NameInflectionService::genitive($name) . '>',
                        ),
                        GameHighlight::VERY_HIGH_RARITY + 20,
                    ),
                );
            }
        } catch (Throwable) {
            // Ignore
        }

        try {
            $game = $player->game;
            // The unified tables hold only LaserMaxx games
            if ($game instanceof LaserMaxxGame || $game instanceof Evo5GameView || $game instanceof Evo6GameView) {
                $secondsTotal = $player->deaths * $game->respawn;
                $minutes = $secondsTotal / 60;
                $seconds = $secondsTotal % 60;
                $gameLength = $game->getRealGameLength();

                if ($minutes / $gameLength > 0.3) {
                    $highlights->add(
                        new GameHighlight(
                            GameHighlightType::DEATHS,
                            sprintf(
                                lang(
                                    match ($gender) {
                                        Gender::MALE => '%s strávil %s ve hře vypnutý.',
                                        Gender::FEMALE => '%s strávila %s ve hře vypnutá.',
                                        Gender::OTHER => '%s strávilo %s ve hře vypnuté.',
                                    } . ($minutes / $gameLength > 0.5 ? ' To je víc než polovina hry!' : ''),
                                    context: 'deaths',
                                    domain: 'highlights',
                                ),
                                '@' . $name . '@',
                                sprintf(
                                    lang(
                                        '%d minutu',
                                        '%d minut',
                                        (int)floor($minutes),
                                        'trvání',
                                    ),
                                    floor($minutes),
                                ) .
                                (
                                    $seconds > 0 ?
                                    ' ' . lang('a', context: 'spojka') . ' ' .
                                    sprintf(
                                        lang('%d sekundu', '%d sekund', $seconds, 'trvání'),
                                        $seconds,
                                    )
                                    : ''
                                ),
                            ),
                            (int)(GameHighlight::MEDIUM_RARITY + round(50 * $minutes / $gameLength)),
                        ),
                    );
                }
            }
        } catch (Throwable) {
            // Ignore
        }
    }
}
