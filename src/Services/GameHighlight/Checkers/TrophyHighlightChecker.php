<?php

declare(strict_types=1);

namespace App\Services\GameHighlight\Checkers;

use App\DataObjects\Highlights\GameHighlight;
use App\DataObjects\Highlights\HighlightCollection;
use App\DataObjects\Highlights\TrophyHighlight;
use App\Exceptions\GameModeNotFoundException;
use App\Game\Application\View\PlayerView;
use App\GameModels\Game\Game;
use App\GameModels\Game\Player;
use App\GameModels\Game\PlayerTrophy;
use App\GameModels\Game\Team;
use App\Services\GameHighlight\PlayerHighlightChecker;
use Lsr\LgDomain\Trophy\Trophy;
use Lsr\Logging\Exceptions\DirectoryCreationException;
use Lsr\ObjectValidation\Exceptions\ValidationException;
use Lsr\Orm\Exceptions\ModelNotFoundException;
use Throwable;

class TrophyHighlightChecker implements PlayerHighlightChecker
{
    /**
     *
     * @template T of Team
     * @template G of Game
     * @template P of Player<G, T>
     *
     * @param  P  $player
     * @param  HighlightCollection  $highlights
     * @return void
     * @throws GameModeNotFoundException
     * @throws Throwable
     */
    public function checkPlayer(Player|PlayerView $player, HighlightCollection $highlights): void {
        foreach (PlayerTrophy::SPECIAL_TROPHIES as $trophy) {
            try {
                if ($this->obtained($player, $trophy)) {
                    $highlights->add(new TrophyHighlight($trophy, $player, GameHighlight::VERY_HIGH_RARITY));
                }
            } catch (ModelNotFoundException | ValidationException | DirectoryCreationException) {
            }
        }
        foreach (PlayerTrophy::RARE_TROPHIES as $trophy) {
            try {
                if ($this->obtained($player, $trophy)) {
                    $rarity = GameHighlight::HIGH_RARITY;
                    switch ($trophy) {
                        case 'favouriteTarget':
                            $rarity = GameHighlight::MEDIUM_RARITY;
                            assert($player->favouriteTarget !== null);
                            $rarity += round($player->getHitsPlayer($player->favouriteTarget) / 5);
                            break;
                        case 'favouriteTargetOf':
                            $rarity = GameHighlight::MEDIUM_RARITY;
                            assert($player->favouriteTargetOf !== null);
                            $rarity += round($player->favouriteTargetOf->getHitsPlayer($player) / 5);
                            break;
                        case 'team-50':
                            $rarity = GameHighlight::MEDIUM_RARITY;
                            assert($player->team !== null);
                            $rarity += 50 * min(1.0, ($player->score / $player->team->score));
                            break;
                    }
                    $highlights->add(
                        new TrophyHighlight(
                            $trophy,
                            $player,
                            (int)$rarity,
                        ),
                    );
                }
            } catch (ModelNotFoundException | ValidationException | DirectoryCreationException) {
            }
        }
    }

    /**
     * @phpstan-ignore missingType.generics
     */
    private function obtained(Player|PlayerView $player, string $trophy): bool {
        return $player instanceof PlayerView
            ? $player->hasTrophy(Trophy::from($trophy))
            : $player->trophy->check($trophy);
    }
}
