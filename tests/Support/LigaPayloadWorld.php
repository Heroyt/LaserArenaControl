<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\App;
use App\Core\Info;
use App\Game\Application\GameMigration;
use App\Game\Application\GameMigrationOptions;
use Lsr\Caching\Cache;
use Lsr\Db\DB;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\NoLegacyModeMapping;
use Lsr\Orm\ModelRepository;
use Nette\Caching\Cache as NetteCache;
use Tests\Support\Pages\PageWorld;

use function assert;

/**
 * Games with everything a payload for LaserLiga can name: accounts, a group of games of both systems, a tournament match,
 * a table, music, players of one name in one team, a spare team row, rows without relative values and a type the
 * migration changes. The rows are added to the legacy tables of a world of golden games, in the caller's transaction.
 */
final class LigaPayloadWorld
{
    /** Name in the world => golden result file */
    public const array GAMES = [
        'evo5-team'     => 'evo5-0504011-0031_archive-1-team-deathmachbm',
        'evo5-solo'     => 'evo5-0504011-0075_archive-2-solo-deathmach',
        'evo5-bases'    => 'evo5-0504011-0053_archive-3-team-zakladny',
        'evo6-team'     => 'evo6-0602022-fs-0589-01-t-dm-13-bm',
        'evo6-solo'     => 'evo6-0602022-fs-0174-02-s-dm-bm',
        'evo6-tma'      => 'evo6-0602022-fs-0309-01-t-tma-13-bm',
        'evo6-survival' => 'evo6-0602022-fs-0115-04-t-survival-bm',
        'evo6-no-team'  => 'evo6-0602022-0010-new-team-play',
    ];

    /** An account as LaserLiga's `games/<code>/users` describes it */
    public static function ligaAccount(string $code): array {
        return [
            'id'          => 4,
            'nickname'    => 'Liga account',
            'code'        => $code,
            'arena'       => 1,
            'email'       => 'account@example.com',
            'birthday'    => null,
            'stats'       => [
                'gamesPlayed' => 10, 'arenasPlayed' => 1, 'rank' => 321, 'averageAccuracy' => 45.5, 'averagePosition' => 2.5,
                'maxAccuracy' => 90, 'maxScore' => 5000, 'maxSkill' => 700, 'shots' => 1000, 'averageShots' => 100.5,
                'averageShotsPerMinute' => 10.5, 'totalMinutes' => 150, 'kd' => 1.5, 'hits' => 300, 'deaths' => 200,
            ],
            'connections' => [],
        ];
    }

    public static function arrange(PageWorld $world): void {
        $game = static fn (string $name): int => (int) $world->game($name)->id;
        $teamOf = static fn (string $table, int $id, int $vest): ?int => DB::select($table, '[id_team]')
            ->where('[id_game] = %i AND [vest] = %i', $id, $vest)->fetchSingle(false);

        // The unified tables keep no remaining lives of games before April 2025 (D-144), so the games are played later:
        // `LegacyGameDataTest` has the older case
        foreach (['evo5_games', 'evo6_games'] as $table) {
            // Into 2026: in the past, so the games stay finished (`end` first, the year is read from the old start)
            DB::query(
                'UPDATE %n SET [end] = [end] + INTERVAL (2026 - YEAR([start])) YEAR, [start] = [start] + INTERVAL (2026 - YEAR([start])) YEAR WHERE [start] < %s',
                $table,
                '2025-04-01',
            );
        }

        // The regression models the arena has, for rows without relative values and for the players linked at sending
        foreach (['hitModelTEAM', 'deathModelTEAM'] as $key) {
            Info::set($key, [30.0, 2.0, 3.0, 0.5]);
        }
        foreach (['hitModelSOLO', 'deathModelSOLO'] as $key) {
            Info::set($key, [20.0, 2.5, 1.0]);
        }
        // Nothing was sent yet
        DB::query('UPDATE [evo5_games] SET [sync] = 0');
        DB::query('UPDATE [evo6_games] SET [sync] = 0');

        // Accounts
        DB::insert('players', ['code' => '1-PAYL1', 'nickname' => 'Registered one', 'email' => 'one@example.com', 'rank' => 512]);
        $first = DB::getInsertId();
        DB::insert('players', ['code' => '1-PAYL2', 'nickname' => 'Registered two', 'email' => 'two@example.com', 'rank' => 99]);
        $second = DB::getInsertId();
        DB::update('evo6_players', ['id_user' => $first], ['[id_game] = %i AND [vest] = 3', $game('evo6-team')]);
        DB::update('evo5_players', ['id_user' => $second], ['[id_game] = %i AND [vest] = 1', $game('evo5-solo')]);

        // One name twice in one team (EVO-5), and twice in a solo game (EVO-6): the legacy game links them
        $team = $game('evo5-team');
        DB::update('evo5_players', ['name' => 'Twin', 'id_team' => $teamOf('evo5_players', $team, 1)], ['[id_game] = %i AND [vest] IN (1, 2)', $team]);
        DB::update('evo6_players', ['name' => 'Twin'], ['[id_game] = %i AND [vest] IN (1, 2)', $game('evo6-solo')]);

        // A spare empty team row of a colour that has players: the legacy game shows the later one
        $bases = $game('evo5-bases');
        $colour = DB::select('evo5_teams', '[color]')->where('[id_game] = %i', $bases)->orderBy('[id_team]')->fetchSingle(false);
        DB::insert('evo5_teams', ['id_game' => $bases, 'color' => $colour, 'name' => 'Spare team', 'score' => 0, 'position' => 9]);

        // A music mode, a table, a group over both systems
        DB::insert('music', ['name' => 'Payload music', 'file_name' => '/missing.mp3', 'order' => 1, 'group' => 'Payload']);
        DB::update('evo6_games', ['id_music' => DB::getInsertId()], ['[id_game] = %i', $game('evo6-team')]);
        DB::insert('tables', ['name' => 'Payload table', 'grid_col' => 1, 'grid_row' => 1, 'grid_width' => 1, 'grid_height' => 1]);
        $table = DB::getInsertId();
        DB::update('evo6_games', ['id_table' => $table], ['[id_game] = %i', $game('evo6-team')]);
        DB::insert('table_games', ['code' => $world->code('evo6-team'), 'id_table' => $table]);
        DB::insert('game_groups', ['name' => 'Payload group', 'active' => true]);
        $group = DB::getInsertId();
        DB::update('evo6_games', ['id_group' => $group], ['[id_game] IN %in', [$game('evo6-team'), $game('evo6-solo'), $game('evo6-tma')]]);
        DB::update('evo5_games', ['id_group' => $group], ['[id_game] = %i', $team]);

        // A tournament match with its teams and players
        DB::insert('tournaments', ['name' => 'Payload cup', 'format' => 'TEAM', 'start' => '2026-09-18 10:00:00', 'id_public' => 55]);
        $tournament = DB::getInsertId();
        DB::insert('tournament_teams', ['id_tournament' => $tournament, 'name' => 'Payload team', 'points' => 1, 'id_public' => 77]);
        $tournamentTeam = DB::getInsertId();
        DB::insert('tournament_players', ['id_tournament' => $tournament, 'id_team' => $tournamentTeam, 'nickname' => 'Entrant', 'captain' => true, 'sub' => false, 'id_public' => 88]);
        $tournamentPlayer = DB::getInsertId();
        DB::insert('tournament_games', ['id_tournament' => $tournament, 'code' => $world->code('evo5-team'), 'start' => '2026-09-18 10:00:00']);
        DB::update('evo5_players', ['id_tournament_player' => $tournamentPlayer], ['[id_game] = %i AND [vest] = 3', $team]);
        DB::update('evo5_teams', ['id_tournament_team' => $tournamentTeam], ['[id_game] = %i AND [id_team] = %i', $team, $teamOf('evo5_players', $team, 3)]);

        // Old rows hold no relative values, and repeat hitOwn where deathOwn belongs
        DB::update('evo5_players', ['relative_hits' => null, 'relative_deaths' => null], ['[id_game] IN %in', [$team, $game('evo5-solo')]]);
        DB::update('evo6_players', ['relative_hits' => null, 'relative_deaths' => null], ['[id_game] = %i', $game('evo6-solo')]);
        DB::query('UPDATE [evo5_games] SET [scoring_death_own] = [scoring_hit_own] WHERE [id_game] = %i', $team);

        self::forget();
    }

    /** Moves the games of the legacy tables to the unified ones, without recalculating, and deletes the legacy games. */
    public static function migrate(): void {
        $migration = App::getServiceByType(GameMigration::class);
        assert($migration !== null);
        $options = new GameMigrationOptions(new NoLegacyModeMapping(), write: true, recalculate: false);
        foreach ([System::Evo5, System::Evo6] as $system) {
            $migration->backfill($migration->source($system), $options);
            DB::query('DELETE FROM %n', $system->value . '_games');
        }
        self::forget();
    }

    public static function forget(): void {
        Info::clearStaticCache();
        ModelRepository::clearInstances();
        $cache = App::getService('cache');
        assert($cache instanceof Cache);
        $cache->clean([NetteCache::All => true]);
    }
}
