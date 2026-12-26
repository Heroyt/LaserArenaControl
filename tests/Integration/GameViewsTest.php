<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Game\Application\GameMigration;
use App\Game\Application\GameMigrationOptions;
use App\Game\Application\View\GameView;
use App\Game\Application\View\GameViews;
use App\Game\Application\View\ModeView;
use App\Game\Application\View\PlayerView;
use App\Game\Application\View\TeamView;
use App\Game\Application\View\TodayView;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\GameModes\AbstractMode;
use App\GameModels\Game\GameModes\CustomResultsMode;
use App\GameModels\Game\Lasermaxx\Evo5\Game as Evo5Game;
use App\GameModels\Game\Lasermaxx\Evo5\Player as Evo5Player;
use App\GameModels\Game\Lasermaxx\Evo5\Team as Evo5Team;
use App\GameModels\Game\Lasermaxx\Evo6\Player as Evo6Player;
use App\GameModels\Game\Lasermaxx\Evo6\Team as Evo6Team;
use App\GameModels\Game\Lasermaxx\Game as LaserMaxxGame;
use App\GameModels\Game\Lasermaxx\Player as LaserMaxxPlayer;
use App\GameModels\Game\Lasermaxx\Team as LaserMaxxTeam;
use App\GameModels\Game\Team;
use App\GameModels\Game\Today;
use Lsr\Core\App;
use Lsr\Db\DB;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\NoLegacyModeMapping;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Pages\UsesPageWorld;

/**
 * The views of migrated games against the legacy models of the same games, which the templates read until they move:
 * one template shows either of them, so every value it takes must be the same. The games are migrated without
 * recalculation in a transaction that is rolled back.
 */
final class GameViewsTest extends TestCase
{
    use UsesPageWorld;

    private static function games(): array {
        $games = [];
        foreach ([
            'evo5-0504006-0616_archive-3-team-tma',
            'evo5-0504006-0619_archive-3-team-apokalypsa',
            'evo5-0504010-0086_archive-3-team-csgo',
            'evo5-0504011-0053_archive-3-team-zakladny',
            'evo5-0504013-0954_archive-3-solo-survival',
            'evo5-0504013-0957_archive-3-team-zakladny',
            'evo5-0504013-pardubice-0154-1-dm',
            'evo5-0504014-0025_archive-3-team-zakladny-mz',
            'evo6-0602022-0064-06-csgo',
            'evo6-0602022-fs-0115-04-t-survival-bm',
            'evo6-0602022-fs-0303-05-zakladny-mz',
            'evo6-0602022-fs-0589-01-t-dm-13-bm',
            'evo6-0602022-fs-0755-08-barvicky',
            'evo6-0602022-fs-0174-02-s-dm-bm',
            'evo6-0602022-0010-new-team-play',
        ] as $fixture) {
            $games[$fixture] = $fixture;
        }
        return $games;
    }

    protected function tearDown(): void {
        DB::getConnection()->rollback();
        ModelRepository::clearInstances();
        parent::tearDown();
    }

    protected function setUp(): void {
        parent::setUp();
        $this->world();
        DB::getConnection()->begin();
        DB::delete('games', ['1 = 1']);
        $migration = App::getServiceByType(GameMigration::class);
        self::assertNotNull($migration);
        $options = new GameMigrationOptions(new NoLegacyModeMapping(), write: true, recalculate: false);
        foreach ([System::Evo5, System::Evo6] as $system) {
            $migration->backfill($migration->source($system), $options);
        }
    }

    #[Test]
    public function a_view_shows_the_values_of_the_legacy_game(): void {
        $views = App::getServiceByType(GameViews::class);
        self::assertNotNull($views);
        foreach (array_keys(self::games()) as $name) {
            $code = $this->world()->code($name);
            $legacy = GameFactory::getByCode($code);
            self::assertInstanceOf(LaserMaxxGame::class, $legacy, $name);
            $view = $views->byCode($code);
            self::assertNotNull($view, $name);
            self::assertSame($this->values($legacy, $legacy instanceof Evo5Game
                ? new Today($legacy, new Evo5Player(), new Evo5Team())
                : new Today($legacy, new Evo6Player(), new Evo6Team())), $this->values($view, $views->today($view)), $name);
        }
        self::assertNull($views->byCode('unknown'));
    }

    /**
     * Everything the print and the results page read from a game.
     *
     * @param LaserMaxxGame<LaserMaxxTeam<*, *>, LaserMaxxPlayer<*, *>>|GameView $game
     *
     * @return array<string, mixed>
     */
    private function values(LaserMaxxGame|GameView $game, Today|TodayView $today): array {
        $player = static fn (LaserMaxxPlayer|PlayerView $player): array => [
            'vest'              => (int) $player->vest,
            'name'              => $player->name,
            'score'             => $player->score,
            'shots'             => $player->shots,
            'accuracy'          => $player->accuracy,
            'hits'              => $player->hits,
            'deaths'            => $player->deaths,
            'hitsOwn'           => $player->hitsOwn,
            'deathsOwn'         => $player->deathsOwn,
            'hitsOther'         => $player->hitsOther,
            'deathsOther'       => $player->deathsOther,
            'color'             => $player->color,
            'team'              => $player->team?->name,
            'lives'             => $player->getRemainingLives(),
            'ammoRest'          => $player->ammoRest,
            'bonus'             => isset($player->bonus) ? $player->bonus->getArray() : null,
            'favouriteTarget'   => $player->favouriteTarget?->name,
            'favouriteTargetOf' => $player->favouriteTargetOf?->name,
            'bestAt'            => $player->getBestAt(),
        ];
        $mode = $game->mode;
        self::assertTrue($mode instanceof AbstractMode || $mode instanceof ModeView);
        $win = $mode->getWin($game);
        $players = [];
        $places = [];
        foreach ($game->playersSorted as $one) {
            $row = $player($one);
            $row['hitMatrix'] = array_values(array_map(static fn (LaserMaxxPlayer|PlayerView $other): int => $one->getHitsPlayer($other), $game->playersSorted->getAll()));
            $players[] = $row;
            foreach (['score', 'accuracy', 'hits', 'deaths'] as $property) {
                $places[] = $today->getPlayerOrder($one, $property);
            }
        }
        $teams = [];
        $bases = [];
        foreach ($game->teamsSorted as $team) {
            $teams[] = [
                $team->name,
                $team->color,
                $team->score,
                $team->getScore(),
                $team->getHits(),
                $team->getShots(),
                $team->getAccuracy(),
                array_values(array_map(static fn (Team|TeamView $other): int => $team->getHitsTeam($other), $game->teamsSorted->getAll())),
            ];
            if (method_exists($mode, 'getBasesDestroyed') && method_exists($mode, 'getBaseNameForTeam')) {
                $bases[] = [$mode->getBasesDestroyed($team), $mode->getBaseNameForTeam($team)];
            }
        }
        $bests = [];
        foreach ($game->getBestsFields() as $key => $label) {
            $bests[$key] = [$label, $game->getBestPlayer($key)?->name];
        }
        return [
            'code'       => $game->code,
            'start'      => $game->start?->format('Y-m-d H:i:s'),
            'fileNumber' => $game->fileNumber ?? null,
            'mode'       => [$mode->getName(), $mode->isSolo(), $mode->isTeam(), (array) $mode->settings],
            'custom'     => $mode instanceof CustomResultsMode ? $mode->getCustomResultsTemplate() : null,
            'winner'     => $win === null ? null : [$win instanceof Team || $win instanceof TeamView, $win->name],
            'colors'     => $game->getTeamColors(),
            'music'      => $game->getMusic()?->name,
            'lives'      => $game->lives,
            'ammo'       => $game->ammo,
            'mines'      => $game->isMinesOn(),
            'maxScore'   => $game->getMaxScore(),
            'minScore'   => $game->getMinScore(),
            'today'      => [$today->games, $today->teams, $today->players],
            'places'     => $places,
            'players'    => $players,
            'teams'      => $teams,
            'bases'      => $bases,
            'bests'      => $bests,
        ];
    }
}
