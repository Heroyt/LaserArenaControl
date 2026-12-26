<?php

declare(strict_types=1);

namespace Tests\Integration;

use DateTimeImmutable;
use Lsr\Core\App;
use Lsr\LgDomain\Db\DibiGameRepository;
use Lsr\LgDomain\Exception\DuplicateGameCode;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\GameType;
use Lsr\LgDomain\Game\Player;
use Lsr\LgDomain\Game\Settings\Evo5Settings;
use Lsr\LgDomain\Game\Settings\Evo6Settings;
use Lsr\LgDomain\Game\Settings\GameSettings;
use Lsr\LgDomain\Game\Settings\ScoringRules;
use Lsr\LgDomain\Game\Settings\SwitchRules;
use Lsr\LgDomain\Game\Settings\VipRules;
use Lsr\LgDomain\Game\Settings\ZombieRules;
use Lsr\LgDomain\Game\Stats\BonusCounts;
use Lsr\LgDomain\Game\Stats\Evo5PlayerStats;
use Lsr\LgDomain\Game\Stats\Evo6PlayerStats;
use Lsr\LgDomain\Game\Stats\PlayerStats;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Game\Team;
use Lsr\LgDomain\Game\Timing;
use Lsr\LgDomain\Migration\Verify\GameFlattener;
use Lsr\LgDomain\Repository\GameRepository;
use Lsr\LgDomain\Repository\TimelineRepository;
use Lsr\LgDomain\Testing\GameRepositoryTestCase;
use Lsr\LgDomain\Timeline\HitCompleteness;
use Lsr\LgDomain\Timeline\HitEvent;
use Lsr\LgDomain\Timeline\Timeline;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\UnifiedGamesSandbox;

/**
 * The game repository of LAC: the package's contract, taken from the container, and what LAC's data adds to it.
 *
 * Needs the database installed (`bin/console install`); run with `composer test:integration`. Every test runs in a
 * transaction that is rolled back.
 */
final class DibiGameRepositoryTest extends GameRepositoryTestCase
{
    use UnifiedGamesSandbox;

    protected function createRepository(): GameRepository {
        $repository = App::getServiceByType(GameRepository::class);
        self::assertInstanceOf(DibiGameRepository::class, $repository);

        return $repository;
    }

    protected function createRosterMemberId(): int {
        $this->db->insert('session_groups', ['name' => 'Repository test', 'created_at' => '2026-12-01 10:00:00']);
        $this->db->insert('roster_members', ['session_group_id' => $this->db->getInsertId(), 'name' => 'Member']);

        return $this->db->getInsertId();
    }

    /** @return iterable<string, array{System, GameSettings|null, PlayerStats|null}> */
    public static function systems(): iterable {
        $scoring = new ScoringRules(1, -2, 3, -4, 5, -6, 7, 8, 9, 10, 11, 12, 13, 14);
        $vip = new VipRules(true, 15, 16, 17, false, 18, 2, true, false);
        $zombie = new ZombieRules(false, 19, 20, 21, true, 3);
        $switch = new SwitchRules(true, 22);
        yield 'evo5' => [
            System::Evo5,
            new Evo5Settings($scoring, 23, true, false, $vip, $zombie, $switch),
            new Evo5PlayerStats(31, -32, 33, 34, 35, 36, 37, 38, 39, new BonusCounts(1, 2, 3, 4), true, 1.25, 0.5, 'card-1'),
        ];
        yield 'evo6' => [
            System::Evo6,
            new Evo6Settings($scoring, 4, 41, 42, 43, 44, 45, 46, 23, false, true, 5, $vip, $zombie, 47, 48, 49, $switch),
            new Evo6PlayerStats(31, -32, 33, 34, 35, 36, 50, 51, 52, -53, 54, 37, 38, 39, 55, 56, 57, 58, true, false, null, 2.75, ''),
        ];
        yield 'laserforce, without extension tables' => [System::LaserForce, null, null];
    }

    #[Test]
    #[DataProvider('systems')]
    public function every_field_of_a_game_comes_back(System $system, ?GameSettings $settings, ?PlayerStats $stats): void {
        $this->db->insert('music', ['id_music' => 900, 'name' => 'Repository test']);
        $this->db->insert('game_groups', ['id_group' => 901, 'name' => 'Repository test']);
        $this->db->insert('players', ['id_user' => 902, 'code' => 'T-902', 'nickname' => 'Test', 'email' => 't@example.com']);
        // The entrant the first player is linked to
        $this->db->insert('tournaments', ['id_tournament' => 903, 'name' => 'Repository test', 'start' => new DateTimeImmutable('2026-12-01')]);
        $this->db->insert('tournament_players', ['id_player' => 77, 'id_tournament' => 903, 'nickname' => 'Test']);
        $game = new Game(
            system: $system,
            code: 'full',
            start: new DateTimeImmutable('2026-12-01 10:00:00'),
            type: GameType::Team,
            modeName: 'Týmový deathmatch',
            modeCode: 'tdm',
            end: new DateTimeImmutable('2026-12-01 10:15:00'),
            fileTime: new DateTimeImmutable('2026-12-01 10:15:01'),
            importTime: new DateTimeImmutable('2026-12-01 10:15:02'),
            syncedAt: new DateTimeImmutable('2026-12-01 10:15:03'),
            resultsFile: 'lmx/results/0001.game',
            fileNumber: 1,
            timing: new Timing(20, 15, 10),
            lives: 9999,
            ammo: 0,
            respawn: 5,
            allowFriendlyFire: false,
            musicId: 900,
            groupId: 901,
            visited: true,
            photosSecret: 'secret',
            photosPublic: true,
            meta: ['hash' => 'abc', 'p1n' => ['Jméno', 2]],
            settings: $settings,
        );
        $red = new Team(0, 'Červení', score: -10, bonus: 0, position: 2);
        // A team whose colour was lost, and one without players.
        $lost = new Team(null, 'Lost', score: 20, position: 1);
        $game->addTeam($red);
        $game->addTeam($lost);
        $game->addTeam(new Team(5, 'Empty', position: 3));
        $first = new Player($system, 3, 'Hráč 3', -15, -20, 300, 45, 12, 34, 2, 10, 2, 30, 4, 902, 77, $stats);
        $second = new Player($system, 7, 'Hráč 7', score: 100, position: 1);
        $alone = new Player($system, 12, 'Without a team');
        $game->addPlayer($first, $red);
        $game->addPlayer($second, $lost);
        $game->addPlayer($alone);
        $first->addHits($second, 12);
        $first->addHits($alone, 0);
        $second->addHits($first, 34);
        $repository = $this->createRepository();

        $repository->save($game);
        self::assertNotNull($game->id);
        $loaded = $repository->find($game->id);

        self::assertNotNull($loaded);
        self::assertSame(GameFlattener::flatten($game), GameFlattener::flatten($loaded));
        self::assertNull($loaded->player(12)?->team);
    }

    #[Test]
    public function a_game_without_teams_players_or_hits_comes_back(): void {
        $repository = $this->createRepository();
        $solo = new Game(System::Evo5, 'solo', new DateTimeImmutable('2026-12-01 10:00:00'), GameType::Solo);
        $solo->addPlayer(new Player(System::Evo5, 1, 'A'));
        $solo->addPlayer(new Player(System::Evo5, 2, 'B'));
        $empty = new Game(System::Evo5, 'empty', new DateTimeImmutable('2026-12-01 11:00:00'));

        $repository->save($solo);
        $repository->save($empty);
        $loaded = $repository->startedOn(new DateTimeImmutable('2026-12-01'));

        self::assertSame(
            [GameFlattener::flatten($solo), GameFlattener::flatten($empty)],
            array_map(GameFlattener::flatten(...), $loaded),
        );
        self::assertSame(0, $this->rowCount('game_hits'));
    }

    #[Test]
    public function saving_a_changed_game_again_replaces_its_children_and_keeps_their_ids(): void {
        $repository = $this->createRepository();
        $game = self::team('again');
        $repository->save($game);
        self::assertNotNull($game->id);
        $keptTeam = $game->team(0)?->id;
        $keptPlayer = $game->player(1)?->id;

        // The same game read again from its result file, with one player fewer.
        $changed = new Game(System::Evo6, 'again', new DateTimeImmutable('2026-12-01 10:00:00'), settings: new Evo6Settings(hitGainAmmo: 1));
        $changed->assignId($game->id);
        $team = new Team(0, 'Red', score: 5);
        $team->assignId($keptTeam ?? 0);
        $changed->addTeam($team);
        $player = new Player(System::Evo6, 1, 'A', score: 7, stats: new Evo6PlayerStats(calories: 3));
        $player->assignId($keptPlayer ?? 0);
        $changed->addPlayer($player, $team);
        $player->addHits($player, 0);

        $repository->save($changed);
        $repository->save($changed);
        $loaded = $repository->find($game->id);

        self::assertNotNull($loaded);
        self::assertSame(GameFlattener::flatten($changed), GameFlattener::flatten($loaded));
        self::assertSame([$keptTeam, $keptPlayer], [$loaded->team(0)?->id, $loaded->player(1)?->id]);
        self::assertSame(
            [1, 1, 1, 1, 1, 1],
            array_map($this->rowCount(...), ['games', 'game_settings_evo6', 'game_teams', 'game_players', 'game_player_stats_evo6', 'game_hits']),
        );
    }

    #[Test]
    public function a_rejected_save_writes_nothing_and_assigns_no_id(): void {
        $repository = $this->createRepository();
        $repository->save(self::team('taken'));
        $second = self::team('taken');

        try {
            $repository->save($second);
            self::fail('The code is taken.');
        } catch (DuplicateGameCode) {
        }

        self::assertNull($second->id);
        self::assertNull($second->team(0)?->id);
        self::assertNull($second->player(1)?->id);
        self::assertSame([1, 2], [$this->rowCount('games'), $this->rowCount('game_players')]);
        // Another code and the same objects: nothing of the failed attempt sticks to them.
        $second->code = 'free';
        $repository->save($second);
        self::assertSame(2, $this->rowCount('games'));
    }

    #[Test]
    public function saving_a_game_again_keeps_its_timeline_and_removing_it_takes_the_timeline_along(): void {
        $repository = $this->createRepository();
        $timelines = App::getServiceByType(TimelineRepository::class);
        self::assertInstanceOf(TimelineRepository::class, $timelines);
        $game = self::team('timed');
        $repository->save($game);
        self::assertNotNull($game->id);
        $timeline = new Timeline([new HitEvent(1, 10, 1, 2)], new HitCompleteness(1, 1, 3));
        $timelines->save($game->code, $timeline);

        $repository->save($game);
        self::assertEquals($timeline, $timelines->find($game->code));

        $repository->remove($game);
        self::assertNull($timelines->find($game->code));
        self::assertSame(0, $this->rowCount('game_players'));
    }

    private static function team(string $code): Game {
        $game = new Game(System::Evo6, $code, new DateTimeImmutable('2026-12-01 10:00:00'), settings: new Evo6Settings());
        $red = new Team(0, 'Red');
        $game->addTeam($red);
        $first = new Player(System::Evo6, 1, 'A', stats: new Evo6PlayerStats());
        $second = new Player(System::Evo6, 2, 'B', stats: new Evo6PlayerStats());
        $game->addPlayer($first, $red);
        $game->addPlayer($second, $red);
        $first->addHits($second, 3);

        return $game;
    }
}
