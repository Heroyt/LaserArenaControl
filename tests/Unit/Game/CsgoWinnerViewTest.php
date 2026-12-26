<?php

declare(strict_types=1);

namespace Tests\Unit\Game;

use App\Game\Application\View\CustomResultsModeView;
use App\Game\Application\View\Evo5GameView;
use App\Game\Application\View\ModeView;
use App\GameModels\Game\Lasermaxx\GameModes\CSGO;
use DateTimeImmutable;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\Player;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Game\Team;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The winner of CS:GO on a view of a unified game, by the rule of the legacy mode: a team is out only when its lives
 * less its deaths are exactly 0. Teams that died more often than they had lives count as alive (the legacy mode asserts
 * that it cannot happen, which production does not check), so the legacy mode cannot be asked in a test.
 */
final class CsgoWinnerViewTest extends TestCase
{
    /** Teams as `[deaths, hits]` of each player, with 3 lives each */
    public static function games(): array {
        return [
            'more deaths than lives are not out' => [[[[4, 5], [3, 4]], [[3, 2], [2, 2], [2, 2], [2, 1]]], 0],
            'both alive: most hits'              => [[[[2, 9], [1, 0]], [[1, 1], [1, 1]]], 0],
            'exactly out loses against alive'    => [[[[3, 9]], [[1, 1]]], 1],
            'three teams below zero: most hits'  => [[[[4, 2]], [[5, 7]], [[6, 3]]], 1],
            'the only survivor without a hit'    => [[[[3, 5]], [[0, 0]], [[3, 4]]], null],
        ];
    }

    /**
     * @param list<list<array{int,int}>> $teams
     */
    #[Test]
    #[DataProvider('games')]
    public function the_winner_is_the_one_the_legacy_mode_picks(array $teams, ?int $winner): void {
        $game = new Game(System::Evo5, 'code', new DateTimeImmutable('2024-01-01'), lives: 3);
        $vest = 0;
        foreach ($teams as $color => $players) {
            $team = new Team($color, 'Team ' . $color);
            $game->addTeam($team);
            foreach ($players as [$deaths, $hits]) {
                ++$vest;
                $game->addPlayer(new Player(System::Evo5, $vest, 'Player ' . $vest, hits: $hits, deaths: $deaths), $team);
            }
        }
        $mode = ModeView::of(new CSGO());
        self::assertInstanceOf(CustomResultsModeView::class, $mode);

        self::assertSame($winner, $mode->getWin(new Evo5GameView($game, $mode))?->color);
    }
}
