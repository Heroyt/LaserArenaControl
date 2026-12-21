<?php

declare(strict_types=1);

namespace App\Competition\Install;

use App\Competition\Gate\Screens\TournamentGamesScreen;
use App\Competition\Gate\Screens\TournamentPlayersScreen;
use App\Competition\Gate\Screens\TournamentResultsScreen;
use App\Competition\Gate\Screens\TournamentStandingsScreen;
use App\Gate\Logic\ScreenTriggerType;
use App\Gate\Models\GateScreenModel;
use App\Gate\Models\GateType;
use App\Gate\Screens\Results\ResultsScreen;
use App\Gate\Settings\ResultsSettings;
use App\Install\InstallInterface;
use App\Install\InstallPrints;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Seeds the locked `tournament_default` results board (gate type) and keeps its tournament screens complete.
 */
class TournamentGateSeeder implements InstallInterface
{
    use InstallPrints;

    public const string NAME = 'Turnaje';

    public static function install(bool $fresh = false, ?OutputInterface $output = null): bool {
        self::printInfo('Installing ' . self::NAME, $output);
        try {
            self::seed();
        } catch (Throwable $e) {
            self::printError(self::NAME . ' installation failed: ' . $e->getMessage(), $output);
            return false;
        }
        return true;
    }

    private static function seed(): void {
        $gateType = GateType::getBySlug('tournament_default');
        if ( ! isset($gateType)) {
            $gateType = new GateType();
            $gateType->setName('Turnaj')
                ->setSlug('tournament_default')
                ->setLocked(true)
                ->setDescription('Základní výsledková tabule turnajových výsledků');

            $games = new GateScreenModel();
            $games->setOrder(90)
                ->setScreenSerialized(TournamentGamesScreen::getDiKey())
                ->setTrigger(ScreenTriggerType::DEFAULT);

            $standings = new GateScreenModel();
            $standings->setOrder(95)
                ->setScreenSerialized(TournamentStandingsScreen::getDiKey())
                ->setTrigger(ScreenTriggerType::DEFAULT);

            $players = new GateScreenModel();
            $players->setOrder(100)
                ->setScreenSerialized(TournamentPlayersScreen::getDiKey())
                ->setTrigger(ScreenTriggerType::DEFAULT);

            $idle = new GateScreenModel();
            $idle->setOrder(105)
                ->setScreenSerialized(TournamentResultsScreen::getDiKey())
                ->setTrigger(ScreenTriggerType::DEFAULT);

            $results = new GateScreenModel();
            $results->setOrder(10)
                ->setTrigger(ScreenTriggerType::GAME_ENDED)
                ->setScreenSerialized(ResultsScreen::getDiKey())
                ->setSettings(new ResultsSettings());

            $gateType->addScreenModel($games, $standings, $players, $idle, $results);

            $gateType->save();
        }

        self::addScreenIfMissing($gateType, TournamentGamesScreen::getDiKey(), 90);
        self::addScreenIfMissing($gateType, TournamentStandingsScreen::getDiKey(), 95);
        self::addScreenIfMissing($gateType, TournamentPlayersScreen::getDiKey(), 100);
        $gateType->save();
    }

    private static function addScreenIfMissing(GateType $gateType, string $screen, int $order): void {
        foreach ($gateType->screens as $screenModel) {
            if ($screenModel->screenSerialized === $screen) {
                return;
            }
        }

        $screenModel = new GateScreenModel();
        $screenModel->setOrder($order)
            ->setScreenSerialized($screen)
            ->setTrigger(ScreenTriggerType::DEFAULT);
        $gateType->addScreenModel($screenModel);
    }
}
