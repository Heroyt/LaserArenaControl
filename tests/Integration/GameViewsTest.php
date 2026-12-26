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
use Lsr\Caching\Cache;
use Lsr\Core\App;
use Lsr\Db\DB;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\NoLegacyModeMapping;
use Lsr\Orm\ModelRepository;
use Nette\Caching\Cache as NetteCache;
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

    private const string ONE_COLOUR = 'evo5-0504006-0616_archive-3-team-tma';

    /** Games whose first players the test gives one name, with the system and how many */
    private const array LINKED = [
        'evo5-0504013-pardubice-0154-1-dm'          => ['evo5', 2],
        'evo5-0504013-0957_archive-3-team-zakladny' => ['evo5', 3],
        'evo6-0602022-fs-0174-02-s-dm-bm'           => ['evo6', 3],
        'evo6-0602022-fs-0589-01-t-dm-13-bm'        => ['evo6', 2],
    ];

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
        $this->makeLinkedPlayers();
        $this->giveTwoTeamsOneColour();
        DB::delete('games', ['1 = 1']);
        $migration = App::getServiceByType(GameMigration::class);
        self::assertNotNull($migration);
        $options = new GameMigrationOptions(new NoLegacyModeMapping(), write: true, recalculate: false);
        foreach ([System::Evo5, System::Evo6] as $system) {
            $migration->backfill($migration->source($system), $options);
        }
    }

    /**
     * In a team game and in a game with bases, two players of a team get one name, and three in a solo game: the legacy
     * models show each such person as one player, with the numbers added up and the hits on them counted again.
     */
    private function makeLinkedPlayers(): void {
        foreach (self::LINKED as $name => [$system, $count]) {
            $players = DB::getConnection()->connection->query(
                'SELECT p.id_player, p.name FROM %n p JOIN %n g ON g.id_game = p.id_game
                 WHERE g.code = %s AND p.id_team <=> (SELECT f.id_team FROM %n f WHERE f.id_game = g.id_game ORDER BY f.id_player LIMIT 1)
                 ORDER BY p.id_player LIMIT %i',
                $system . '_players',
                $system . '_games',
                $this->world()->code($name),
                $system . '_players',
                $count,
            )->fetchAll();
            self::assertCount($count, $players, $name);
            foreach (array_slice($players, 1) as $player) {
                DB::update($system . '_players', ['name' => $players[0]->name], ['id_player = %i', $player->id_player]);
            }
        }
        // Two players of one user keep their rows: the legacy models do not link by user
        DB::insert('players', ['id_user' => 999999, 'code' => '9-VIEWS', 'nickname' => 'Views', 'email' => 'views@example.com']);
        DB::update('evo5_players', ['id_user' => 999999], [
            'id_game = (SELECT id_game FROM evo5_games WHERE code = %s)',
            $this->world()->code('evo5-0504006-0616_archive-3-team-tma'),
        ]);
        $cache = App::getService('cache');
        self::assertInstanceOf(Cache::class, $cache);
        $cache->clean([NetteCache::All => true]);
        ModelRepository::clearInstances();
    }

    /**
     * Arenas have games with two teams of one colour that both have players. The legacy models keep a game's teams by
     * colour, so the later team is the only one of it; the migration leaves the later one without a colour.
     */
    private function giveTwoTeamsOneColour(): void {
        $teams = DB::select('evo5_teams', '[id_team], [color]')
            ->where('[id_game] = (SELECT [id_game] FROM [evo5_games] WHERE [code] = %s)', $this->world()->code(self::ONE_COLOUR))
            ->orderBy('[id_team]')
            ->fetchAll(cache: false);
        self::assertCount(2, $teams);
        DB::update('evo5_teams', ['color' => $teams[0]->color], ['id_team = %i', $teams[1]->id_team]);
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
            if ($name === self::ONE_COLOUR) {
                self::assertContains(null, array_map(static fn ($team): ?int => $team->color, $view->domain->teams()));
            }
            $linked = isset(self::LINKED[$name]) ? self::LINKED[$name][1] - 1 : 0;
            self::assertCount($view->domain->playerCount() - $linked, $view->players, $name);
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
            'position'          => $player->position,
            'skill'             => $player->skill,
            'miss'              => $player->miss,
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
