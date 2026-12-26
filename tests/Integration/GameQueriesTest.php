<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Competition\Models\Game as TournamentGame;
use App\Competition\Models\Player as TournamentPlayer;
use App\Competition\Models\Tournament;
use App\Game\Application\GameMigration;
use App\Game\Application\GameMigrationOptions;
use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameIndex;
use App\Game\Application\Query\GameReader;
use App\Game\Application\Query\GameRow;
use App\Game\Application\Query\GameSort;
use App\Game\Application\Query\GameStatistics;
use App\Game\Application\Query\PlayerValue;
use App\Game\Application\Query\RegressionData;
use App\Game\Application\Query\RegressionSample;
use App\Game\Application\Query\RegressionValue;
use App\Game\Application\Query\StoredGame;
use App\Game\Application\Query\TournamentPlayerTotals;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\Today;
use App\Models\GameGroup;
use App\Models\MusicMode;
use DateTimeImmutable;
use Dibi\Event;
use Lsr\Caching\Cache;
use Lsr\Core\App;
use Lsr\Db\DB;
use Lsr\LgDomain\Db\DibiGameRepository;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\GameType;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\NoLegacyModeMapping;
use Lsr\Orm\ModelRepository;
use Nette\Caching\Cache as NetteCache;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Pages\UsesPageWorld;

/**
 * The query services on migrated games against the values in the legacy tables, which the screens read until they move.
 * The games are migrated without recalculation in a transaction that each test rolls back.
 */
final class GameQueriesTest extends TestCase
{
    use UsesPageWorld {
        tearDownAfterClass as destroyWorld;
    }

    private const string DAY = '2022-09-18';

    /** @var array{group:int,music:int,tournament:int}|null */
    private static ?array $arranged = null;

    private static function games(): array {
        return [
            'tma'        => 'evo5-0504013-0953_archive-3-team-tma',
            'survival'   => 'evo5-0504013-0954_archive-3-solo-survival',
            'bases'      => 'evo5-0504013-0957_archive-3-team-zakladny',
            'deathmatch' => 'evo5-0504013-pardubice-0154-1-dm',
            'unfinished' => 'evo5-0504011-0026_archive-3-team-csgo',
            'other-day'  => 'evo5-0504011-0035_archive-3-team-apokalypsa',
            'evo6'       => 'evo6-0602022-fs-0589-01-t-dm-13-bm',
            'evo6-solo'  => 'evo6-0602022-fs-0174-02-s-dm-bm',
            'evo6-noone' => 'evo6-0602022-0010-new-team-play',
        ];
    }

    public static function tearDownAfterClass(): void {
        if (self::$arranged !== null) {
            DB::delete(TournamentGame::TABLE, ['[id_tournament] = %i', self::$arranged['tournament']]);
            DB::delete(Tournament::TABLE, ['[id_tournament] = %i', self::$arranged['tournament']]);
            DB::delete(MusicMode::TABLE, ['[id_music] = %i', self::$arranged['music']]);
            self::$arranged = null;
        }
        self::destroyWorld();
    }

    protected function setUp(): void {
        parent::setUp();
        $this->world();
        self::$arranged ??= $this->arrange();
        self::clearCaches();

        DB::getConnection()->begin();
        DB::delete('games', ['1 = 1']);
        $migration = App::getServiceByType(GameMigration::class);
        self::assertNotNull($migration);
        $options = new GameMigrationOptions(new NoLegacyModeMapping(), write: true, recalculate: false);
        foreach ([System::Evo5, System::Evo6] as $system) {
            $migration->backfill($migration->source($system), $options);
        }
    }

    protected function tearDown(): void {
        if (self::$arranged !== null) {
            DB::getConnection()->rollback();
            self::clearCaches();
        }
        parent::tearDown();
    }

    #[Test]
    public function a_whole_game_holds_the_values_of_the_legacy_tables(): void {
        $repository = new DibiGameRepository(DB::getConnection());
        foreach (array_keys(self::games()) as $name) {
            $code = $this->world()->code($name);
            $stored = $this->reader()->byCode($code);
            self::assertNotNull($stored, $name);
            self::assertEquals($this->legacyValues($name), $this->values($stored), $name);
            // The reader hydrates what the library's repository does, for many games at once
            self::assertEquals($repository->findByCode($code), $stored->game, $name);
            self::assertEquals($stored, $this->reader()->byId((int) $stored->game->id), $name);
        }
        self::assertNull($this->reader()->byCode('unknown'));
    }

    #[Test]
    public function a_game_is_found_by_any_of_the_times_it_may_have_started(): void {
        $stored = $this->reader()->byCode($this->world()->code(array_key_first(self::games())));
        self::assertNotNull($stored);
        $start = DateTimeImmutable::createFromInterface($stored->game->start);
        $earlier = $start->modify('-20 seconds');

        self::assertEquals($stored, $this->reader()->byStart($stored->game->system, $earlier, $start));
        self::assertNull($this->reader()->byStart($stored->game->system, $earlier));
        $other = $stored->game->system === System::Evo5 ? System::Evo6 : System::Evo5;
        self::assertNull($this->reader()->byStart($other, $start));
    }

    #[Test]
    public function lists_take_filter_order_and_page_the_games_as_the_legacy_query_does(): void {
        $day = new DateTimeImmutable(self::DAY);
        $all = new GameFilter();

        self::assertSame($this->legacyCodes(), $this->codes($all));
        self::assertSame($this->legacyCodes(finished: true), $this->codes(new GameFilter(finished: true)));
        self::assertSame($this->legacyCodes(date: $day), $this->codes(new GameFilter(from: $day, to: $day)));
        self::assertSame(
            $this->legacyCodes(finished: true, date: $day),
            $this->codes(new GameFilter(from: $day, to: $day, finished: true)),
        );
        self::assertSame($this->legacyCodes('[system] = %s', 'evo6'), $this->codes(new GameFilter(systems: [System::Evo6])));
        self::assertSame(array_slice($this->legacyCodes(), 2, 3), $this->codes($all, limit: 3, offset: 2));
        self::assertSame(array_reverse($this->legacyCodes()), $this->codes($all, descending: false));
        self::assertSame(
            $this->legacyCodes('[id_group] = %i', self::$arranged['group'] ?? 0),
            $this->codes(new GameFilter(groupId: self::$arranged['group'] ?? 0)),
        );
        self::assertSame(
            [$this->world()->code('tma')],
            $this->codes(new GameFilter(codes: [$this->world()->code('tma'), 'unknown'])),
        );
        self::assertSame([], $this->codes(new GameFilter(codes: [])));
        self::assertSame(
            $this->legacyCodes('[id_group] = %i', self::$arranged['group'] ?? 0),
            $this->codes(new GameFilter(groupIds: [self::$arranged['group'] ?? 0, 999_999])),
        );
        self::assertSame([], $this->codes(new GameFilter(groupIds: [])));
        self::assertSame(count(self::games()), $this->index()->count($all));
        self::assertSame(3, $this->index()->count(new GameFilter(systems: [System::Evo6])));
    }

    #[Test]
    public function lists_filter_by_what_the_legacy_screens_ask_about(): void {
        $sent = $this->world()->code('bases');
        self::assertSame([$sent], $this->codes(new GameFilter(synced: true)));
        self::assertSame(array_values(array_diff($this->legacyCodes(), [$sent])), $this->codes(new GameFilter(synced: false)));

        $paired = $this->world()->code('tma');
        self::assertSame([$paired], $this->codes(new GameFilter(inTournament: true)));
        self::assertSame(array_values(array_diff($this->legacyCodes(), [$paired])), $this->codes(new GameFilter(inTournament: false)));
        $tournament = self::$arranged['tournament'] ?? 0;
        self::assertSame([$paired], $this->codes(new GameFilter(tournamentId: $tournament)));
        self::assertSame([], $this->codes(new GameFilter(tournamentId: $tournament + 1)));

        $solo = [];
        foreach (array_keys(self::games()) as $name) {
            $values = $this->legacyValues($name);
            if ($values['type'] === 'SOLO') {
                $solo[] = $values['code'];
            }
        }
        self::assertEqualsCanonicalizing($solo, $this->codes(new GameFilter(type: GameType::Solo)));

        $rankable = DB::select('game_modes', '[id_mode]')->where('[rankable] = 1')->fetchPairs(cache: false);
        self::assertSame(
            $this->legacyCodes('[id_mode] IN %in', $rankable, fields: ['id_mode']),
            $this->codes(new GameFilter(rankable: true)),
        );
        $modeless = $this->world()->code('evo6');
        DB::getConnection()->query(
            'DELETE FROM [game_legacy_modes] WHERE [game_id] = (SELECT [id] FROM [games] WHERE [code] = %s)',
            $modeless,
        );
        $without = [$modeless];
        foreach (array_keys(self::games()) as $name) {
            $values = $this->legacyValues($name);
            if ($values['mode'] === null) {
                $without[] = $values['code'];
            }
        }
        self::assertEqualsCanonicalizing(
            array_values(array_unique([...$this->legacyCodes('[id_mode] IN %in', $rankable, fields: ['id_mode']), ...$without])),
            $this->codes(new GameFilter(rankable: true, orWithoutMode: true)),
        );
        $mode = (int) DB::select('evo5_games', '[id_mode]')->where('[code] = %s', $paired)->fetchSingle(false);
        self::assertSame(
            $this->legacyCodes('[id_mode] = %i', $mode, fields: ['id_mode']),
            $this->codes(new GameFilter(modeNumbers: [$mode])),
        );
    }

    #[Test]
    public function the_index_answers_rows_and_counts_per_day_as_the_legacy_tables_have_them(): void {
        $rows = $this->index()->rows(new GameFilter(), GameSort::Code, descending: false);
        self::assertSame(
            array_map(
                fn (string $name): array => $this->rowOf($this->legacyValues($name)),
                $this->namesByCode(),
            ),
            array_map(static fn (GameRow $row): array => [
                $row->system->value,
                $row->code,
                $row->start->format('Y-m-d H:i:s'),
                $row->end?->format('Y-m-d H:i:s'),
                $row->type->value,
                $row->modeName,
                $row->modeNumber,
                $row->groupId,
                $row->musicId,
            ], $rows),
        );

        $expected = GameFactory::getGamesCountPerDay('Y-m-d', true);
        ksort($expected);
        self::assertSame($expected, $this->index()->countsPerDay(new GameFilter(finished: true)));
    }

    #[Test]
    public function a_call_costs_the_same_queries_for_one_game_as_for_all_of_them(): void {
        $code = $this->world()->code('tma');
        // Games, settings, statistics, teams, players, hits, and the two statements of the transaction
        self::assertSame(8, $this->queries(fn () => $this->reader()->byCode($code)));
        $started = $this->reader()->byCode($code)?->game;
        self::assertNotNull($started);
        self::assertSame(8, $this->queries(fn () => $this->reader()->byStart($started->system, $started->start)));
        // Settings and statistics once more for the second system
        self::assertSame(10, $this->queries(fn () => $this->reader()->find(new GameFilter())));
        self::assertSame(1, $this->queries(fn () => $this->index()->rows(new GameFilter(), limit: 10)));
        self::assertSame(1, $this->queries(fn () => $this->statistics()->places(new GameFilter())));
    }

    #[Test]
    public function statistics_of_a_day_count_and_place_the_players_as_the_legacy_screens_do(): void {
        $day = new DateTimeImmutable(self::DAY);
        // The legacy "today" is one system's: that of the game it is asked about
        $legacy = $this->world()->game('tma');
        $player = $legacy->players->first();
        $team = $legacy->teams->first();
        self::assertNotNull($player);
        self::assertNotNull($team);
        $today = new Today($legacy, $player, $team);
        $filter = new GameFilter(systems: [System::Evo5], from: $day, to: $day);

        $totals = $this->statistics()->totals($filter);
        self::assertSame([$today->games, $today->players, $today->teams], [$totals->games, $totals->players, $totals->teams]);

        $places = $this->statistics()->places($filter);
        foreach ($legacy->players as $each) {
            foreach (PlayerValue::cases() as $value) {
                $property = $value === PlayerValue::HitsOwn ? 'hitsOwn' : $value->value;
                self::assertSame(
                    $today->getPlayerOrder($each, $property),
                    $places->place($value, $each->$property),
                    $each->name . ' ' . $property,
                );
            }
        }
    }

    #[Test]
    public function the_best_players_and_the_music_of_a_period_are_those_of_the_legacy_tables(): void {
        $filter = new GameFilter(finished: true);
        foreach (PlayerValue::cases() as $value) {
            foreach ([0, 200] as $minShots) {
                $expected = array_column(array_slice($this->legacyPlayers($value, $minShots), 0, 3), 'value');
                $best = $this->statistics()->top($filter, $value, 3, $minShots);
                self::assertSame($expected, array_column(array_map(static fn ($p): array => (array) $p, $best), 'value'), $value->value);
                foreach ($best as $standing) {
                    self::assertContainsEquals(
                        ['value' => $standing->value, 'name' => $standing->name, 'vest' => $standing->vest, 'code' => $standing->code],
                        $this->legacyPlayers($value, $minShots),
                        $value->value,
                    );
                }
            }
        }

        $music = [];
        foreach (GameFactory::queryGames(true, fields: ['id_music'])->fetchAll(cache: false) as $row) {
            if ($row->id_music !== null) {
                $music[$row->id_music] = ($music[$row->id_music] ?? 0) + 1;
            }
        }
        arsort($music);
        self::assertNotEmpty($music);
        self::assertSame($music, $this->statistics()->musicCounts($filter));
    }

    #[Test]
    public function tournament_players_have_the_numbers_of_their_games_per_system(): void {
        $entrants = self::$arranged['entrants'] ?? [];
        $expected = [];
        foreach ([System::Evo5, System::Evo6] as $system) {
            $rows = DB::select(
                $system->value . '_players',
                '[id_tournament_player] as [player], COUNT(*) as [games], SUM([skill]) as [skill],
                 MAX([accuracy]) as [accuracy], SUM([shots]) as [shots], SUM([hits_own]) as [hits_own]',
            )
                ->where('[id_tournament_player] IN %in', $entrants)
                ->groupBy('id_tournament_player')
                ->orderBy('id_tournament_player')
                ->fetchAll(cache: false);
            foreach ($rows as $row) {
                $expected[] = new TournamentPlayerTotals(
                    (int) $row->player,
                    $system,
                    (int) $row->games,
                    (int) $row->skill,
                    (int) $row->accuracy,
                    (int) $row->shots,
                    (int) $row->hits_own,
                );
            }
        }
        self::assertCount(3, $expected);

        $actual = null;
        $queries = $this->queries(function () use ($entrants, &$actual): void {
            $actual = $this->statistics()->tournamentPlayers(new GameFilter(), $entrants);
        });

        self::assertEquals($expected, $actual);
        self::assertSame(1, $queries);
        self::assertSame([], $this->statistics()->tournamentPlayers(new GameFilter(), []));
    }

    #[Test]
    public function a_deleted_entrant_is_taken_off_the_migrated_games(): void {
        [$both, $one] = self::$arranged['entrants'] ?? [0, 0];

        DB::delete(TournamentPlayer::TABLE, ['[id_player] = %i', $both]);

        $totals = $this->statistics()->tournamentPlayers(new GameFilter(), [$both, $one]);
        self::assertSame([$one], array_column($totals, 'tournamentPlayerId'));
        foreach ($this->reader()->byCode($this->world()->code('tma'))?->game->players() ?? [] as $player) {
            self::assertNull($player->tournamentPlayerId);
        }
    }

    /** The approved difference: the legacy view fits team models on the colours of a game in which players change them */
    #[Test]
    public function regression_samples_are_those_of_the_legacy_view_without_teams_of_colour_changing_games(): void {
        $data = App::getServiceByType(RegressionData::class);
        self::assertNotNull($data);
        $modes = DB::select('vEvo5RegressionData', '[id_mode]')->groupBy('[id_mode]')->fetchPairs(cache: false);
        self::assertNotEmpty($modes);
        $colours = $this->world()->game('bases');
        DB::update('games', ['mode_name' => 'Barvičky'], ['[code] = %s', $colours->code]);
        self::assertFalse($this->reader()->byCode($colours->code)?->game->hasTeamMates());
        $samples = 0;
        $leftOut = 0;
        foreach (RegressionValue::cases() as $value) {
            foreach (GameType::cases() as $type) {
                foreach ([null, ...$modes] as $mode) {
                    $query = DB::select(
                        'vEvo5RegressionData',
                        'AVG(%n) as [value], teammates, enemies, game_length',
                        $value->value,
                    )->where('[game_type] = %s', $type->value)->groupBy('id_game, enemies, teammates');
                    $mode === null ? $query->where('[rankable] = 1') : $query->where('[id_mode] = %i', $mode);
                    if ($type === GameType::Team) {
                        $leftOut += count((clone $query)->where('[id_game] = %i', $colours->id)->fetchAll(cache: false));
                        $query->where('[id_game] <> %i', $colours->id);
                    }
                    $legacy = $query->fetchAll(cache: false);
                    $expected = array_map(
                        static fn ($row): array => [(float) $row->value, (int) $row->teammates, (int) $row->enemies, (int) $row->game_length],
                        $legacy,
                    );
                    $actual = array_map(
                        static fn (RegressionSample $sample): array => [$sample->value, $sample->teammates, $sample->enemies, $sample->gameLength],
                        $data->samples($value, $type, $mode === null ? null : (int) $mode),
                    );
                    sort($expected);
                    sort($actual);
                    self::assertEquals($expected, $actual, $value->value . ' ' . $type->value . ' ' . ($mode ?? 'rankable'));
                    $samples += count($actual);
                }
            }
        }
        self::assertGreaterThan(0, $samples);
        self::assertGreaterThan(0, $leftOut);
    }

    /** The samples are selected by SQL, the library decides in PHP: they have to agree on every way a game can say it */
    #[Test]
    public function a_game_gives_team_samples_exactly_when_the_library_says_it_has_team_mates(): void {
        $data = App::getServiceByType(RegressionData::class);
        self::assertNotNull($data);
        $code = $this->world()->code('tma');
        $id = (int) DB::select('games', '[id]')->where('[code] = %s', $code)->fetchSingle(false);
        $count = static fn (): int => count($data->samples(RegressionValue::HitsOwn, GameType::Team));
        $with = $count();
        $without = null;

        foreach ([false, true] as $switch) {
            foreach ([false, true] as $zombie) {
                foreach ([null, 'deathmatch', 'barvicky', 'zombie', 'apokalypsa'] as $modeCode) {
                    foreach ([null, '3-TEAM-TMA', 'BARVICKY', 'Barvičky', 'ZOMBIES', 'Apokalypsa'] as $modeName) {
                        DB::update('game_settings_evo5', ['switch_on' => $switch, 'zombie_on' => $zombie], ['[game_id] = %i', $id]);
                        DB::update('games', ['mode_code' => $modeCode, 'mode_name' => $modeName], ['[id] = %i', $id]);
                        $teamMates = $this->reader()->byCode($code)?->game->hasTeamMates();
                        $samples = $count();
                        if ( ! $teamMates) {
                            $without ??= $samples;
                            self::assertLessThan($with, $samples);
                        }
                        self::assertSame($teamMates ? $with : $without, $samples, var_export([$switch, $zombie, $modeCode, $modeName], true));
                    }
                }
            }
        }
        self::assertNotNull($without);
    }

    /** @return array{group:int,music:int,tournament:int,entrants:list<int>} */
    private function arrange(): array {
        $world = $this->world();
        $at = static fn (string $time): DateTimeImmutable => new DateTimeImmutable(self::DAY . ' ' . $time);
        DB::update('evo6_games', ['start' => $at('12:00'), 'end' => $at('12:15')], ['code = %s', $world->code('evo6')]);
        DB::update('evo5_games', ['start' => $at('13:00'), 'end' => null], ['code = %s', $world->code('unfinished')]);
        DB::update('evo5_games', ['sync' => true], ['code = %s', $world->code('bases')]);
        $this->makeEveryoneHisOwnTeam('deathmatch');

        DB::insert(GameGroup::TABLE, ['name' => 'Query test', 'active' => true]);
        $group = DB::getInsertId();
        DB::update('evo5_games', ['id_group' => $group], ['code IN %in', [$world->code('tma'), $world->code('bases')]]);
        DB::update('evo6_games', ['id_group' => $group], ['code = %s', $world->code('evo6')]);

        DB::insert(MusicMode::TABLE, ['name' => 'Query test', 'order' => 1, 'file_name' => 'query-test.mp3']);
        $music = DB::getInsertId();
        DB::update('evo5_games', ['id_music' => $music], ['code IN %in', [$world->code('tma'), $world->code('survival')]]);

        DB::insert(Tournament::TABLE, ['name' => 'Query test', 'start' => $at('10:00'), 'format' => 'TEAM', 'active' => true]);
        $tournament = DB::getInsertId();
        DB::insert(TournamentGame::TABLE, ['id_tournament' => $tournament, 'code' => $world->code('tma'), 'start' => $at('10:00')]);

        // One entrant who played both systems and one who played one game of one
        $entrants = [];
        foreach (['Query both', 'Query one', 'Query none'] as $nickname) {
            DB::insert(TournamentPlayer::TABLE, ['id_tournament' => $tournament, 'nickname' => $nickname]);
            $entrants[] = DB::getInsertId();
        }
        foreach ([['evo5', 'tma', 0], ['evo5', 'bases', 0], ['evo6', 'evo6', 0], ['evo5', 'survival', 1]] as [$system, $name, $entrant]) {
            $player = (int) DB::select([$system . '_players', 'p'], '[p.id_player]')
                ->join($system . '_games', 'g')
                ->on('[g.id_game] = [p.id_game]')
                ->where('[g.code] = %s', $world->code($name))
                ->orderBy('[p.vest]')
                ->fetchSingle(false);
            DB::update($system . '_players', ['id_tournament_player' => $entrants[$entrant]], ['[id_player] = %i', $player]);
        }

        ModelRepository::clearInstances();
        return ['group' => $group, 'music' => $music, 'tournament' => $tournament, 'entrants' => $entrants];
    }

    /**
     * A team game with a solo title and one player in every team, as old arenas have them: the migration makes it a solo
     * game, the legacy screens and regression models take it for a team one.
     */
    private function makeEveryoneHisOwnTeam(string $name): void {
        $game = DB::select('evo5_games', '[id_game]')->where('[code] = %s', $this->world()->code($name))->fetchSingle(false);
        DB::update('evo5_games', ['mode_name' => 'SOLO'], ['[id_game] = %i', $game]);
        $taken = [];
        $color = 10;
        foreach (DB::select('evo5_players', '[id_player], [id_team]')->where('[id_game] = %i', $game)->fetchAll(cache: false) as $player) {
            if (isset($taken[$player->id_team])) {
                DB::insert('evo5_teams', ['id_game' => $game, 'color' => $color, 'name' => 'Team ' . $color, 'score' => 0, 'position' => 0]);
                DB::update('evo5_players', ['id_team' => DB::getInsertId()], ['[id_player] = %i', $player->id_player]);
                $color++;
            }
            $taken[$player->id_team] = true;
        }
    }

    private static function clearCaches(): void {
        $cache = App::getService('cache');
        assert($cache instanceof Cache);
        $cache->clean([NetteCache::All => true]);
        ModelRepository::clearInstances();
    }

    private function reader(): GameReader {
        $service = App::getServiceByType(GameReader::class);
        self::assertNotNull($service);
        return $service;
    }

    private function index(): GameIndex {
        $service = App::getServiceByType(GameIndex::class);
        self::assertNotNull($service);
        return $service;
    }

    private function statistics(): GameStatistics {
        $service = App::getServiceByType(GameStatistics::class);
        self::assertNotNull($service);
        return $service;
    }

    /** @return list<string> Codes as the whole games come; the light rows are the same */
    private function codes(GameFilter $filter, bool $descending = true, ?int $limit = null, int $offset = 0): array {
        $codes = array_map(
            static fn (StoredGame $stored): string => $stored->game->code,
            $this->reader()->find($filter, GameSort::Start, $descending, $limit, $offset),
        );
        self::assertSame(
            $codes,
            array_column($this->index()->rows($filter, GameSort::Start, $descending, $limit, $offset), 'code'),
        );
        return $codes;
    }

    /**
     * @param list<string> $fields Columns the condition needs
     *
     * @return list<string> Codes of the legacy games, the latest first
     */
    private function legacyCodes(
        ?string            $condition = null,
        mixed              $argument = null,
        bool               $finished = false,
        ?DateTimeImmutable $date = null,
        array              $fields = [],
    ): array {
        if ($condition !== null && str_contains($condition, 'id_group')) {
            $fields = ['id_group'];
        }
        $query = GameFactory::queryGames($finished, $date, $fields)->orderBy('start')->desc();
        if ($condition !== null) {
            $query->where($condition, $argument);
        }
        return array_column($query->fetchAll(cache: false), 'code');
    }

    /** @return list<string> Names of the games, by their codes */
    private function namesByCode(): array {
        $names = array_keys(self::games());
        usort($names, fn (string $a, string $b): int => $this->world()->code($a) <=> $this->world()->code($b));
        return $names;
    }

    /** @return array<string, mixed> */
    private function legacyValues(string $name): array {
        $code = $this->world()->code($name);
        $system = str_starts_with(self::games()[$name], 'evo6') ? 'evo6' : 'evo5';
        $game = DB::select($system . '_games', '*')->where('[code] = %s', $code)->fetch(cache: false);
        self::assertNotNull($game, $name);
        $players = DB::select($system . '_players', '*')->where('[id_game] = %i', $game->id_game)->fetchAll(cache: false);
        $teams = DB::select($system . '_teams', '*')->where('[id_game] = %i', $game->id_game)->fetchAll(cache: false);

        $colors = $vests = [];
        $values = [
            'system'   => $system,
            'code'     => $code,
            'start'    => $game->start?->format('Y-m-d H:i:s'),
            'end'      => $game->end?->format('Y-m-d H:i:s'),
            // The one thing the migration decides anew: a game nobody played in a team becomes a solo game
            'type'     => $name === 'evo6-noone' || $name === 'deathmatch' ? 'SOLO' : $game->game_type,
            'modeName' => $game->mode_name,
            'mode'     => $game->id_mode,
            'group'    => $game->id_group,
            'music'    => $game->id_music,
            'teams'    => [],
            'players'  => [],
            'hits'     => [],
        ];
        foreach ($teams as $team) {
            $colors[$team->id_team] = $team->color;
            $values['teams'][$team->color] = [$team->name, $team->score, $team->position];
        }
        foreach ($players as $player) {
            $vests[$player->id_player] = $player->vest;
            $values['players'][$player->vest] = [
                $player->name, $player->score, $player->skill, $player->shots, $player->accuracy, $player->hits,
                $player->deaths, $player->position, $player->hits_own, $player->hits_other, $player->deaths_other,
                $player->id_user, $player->id_team === null ? null : $colors[$player->id_team],
            ];
        }
        foreach (DB::select($system . '_hits', '*')->where('[id_player] IN %in', array_keys($vests))->fetchAll(cache: false) as $hit) {
            $values['hits'][$vests[$hit->id_player]][$vests[$hit->id_target]] = $hit->count;
        }
        return $values;
    }

    /** @return array<string, mixed> */
    private function values(StoredGame $stored): array {
        /** @var Game $game */
        $game = $stored->game;
        $values = [
            'system'   => $game->system->value,
            'code'     => $game->code,
            'start'    => $game->start->format('Y-m-d H:i:s'),
            'end'      => $game->end?->format('Y-m-d H:i:s'),
            'type'     => $game->type->value,
            'modeName' => $game->modeName,
            'mode'     => $stored->modeNumber,
            'group'    => $game->groupId,
            'music'    => $game->musicId,
            'teams'    => [],
            'players'  => [],
            'hits'     => [],
        ];
        foreach ($game->teams() as $team) {
            $values['teams'][$team->color] = [$team->name, $team->score, $team->position];
        }
        foreach ($game->players() as $player) {
            $values['players'][$player->vest] = [
                $player->name, $player->score, $player->skill, $player->shots, $player->accuracy, $player->hits,
                $player->deaths, $player->position, $player->hitsOwn, $player->hitsOther, $player->deathsOther,
                $player->userId, $player->team?->color,
            ];
            foreach ($player->hitsOnPlayers() as $hit) {
                $values['hits'][$player->vest][$hit->target->vest] = $hit->count;
            }
        }
        return $values;
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return list<mixed>
     */
    private function rowOf(array $values): array {
        return [
            $values['system'], $values['code'], $values['start'], $values['end'], $values['type'], $values['modeName'],
            $values['mode'], $values['group'], $values['music'],
        ];
    }

    /** @return list<array{value:int,name:string,vest:int,code:string}> Of the finished legacy games, the best first */
    private function legacyPlayers(PlayerValue $value, int $minShots): array {
        $players = [];
        foreach (['evo5', 'evo6'] as $system) {
            $rows = DB::query(
                'SELECT [p].%n AS [value], [p].[name], [p].[vest], [g].[code] FROM %n [p] JOIN %n [g] ON [g].[id_game] = [p].[id_game]
                 WHERE [g].[end] IS NOT NULL AND [p].[shots] >= %i',
                $value->value,
                $system . '_players',
                $system . '_games',
                $minShots,
            )->fetchAll();
            foreach ($rows as $row) {
                $players[] = ['value' => (int) $row->value, 'name' => $row->name, 'vest' => (int) $row->vest, 'code' => $row->code];
            }
        }
        usort($players, static fn (array $a, array $b): int => $b['value'] <=> $a['value']);
        return $players;
    }

    /** @return int Queries the call sends to the database */
    private function queries(callable $call): int {
        $count = 0;
        $connection = DB::getConnection()->connection;
        $events = $connection->onEvent;
        $connection->onEvent[] = static function (Event $event) use (&$count): void {
            if (($event->type & (Event::QUERY | Event::TRANSACTION)) !== 0) {
                $count++;
            }
        };
        try {
            $call();
        } finally {
            $connection->onEvent = $events;
        }
        return $count;
    }
}
