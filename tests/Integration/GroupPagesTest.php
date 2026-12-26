<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Models\GameGroup;
use App\Models\Group\PlayerPayInfoDto;
use Dom\Element;
use Lsr\Caching\Cache;
use Lsr\Core\App;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use Nette\Caching\Cache as NetteCache;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Pages\PageGolden;
use Tests\Support\Pages\PageProbe;
use Tests\Support\Pages\PageText;
use Tests\Support\Pages\UsesPageWorld;

/**
 * Characterisation of what the pages of a group of games show: the list of the new game page with every player's and
 * team's values over the group's games, one group, and the printed list of players with the games they have to pay.
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:db`.
 */
final class GroupPagesTest extends TestCase
{
    use UsesPageWorld {
        tearDownAfterClass as destroyWorld;
    }

    /** Fixed ids and times keep the pages' JSON the same from run to run */
    private const int GROUP = 9101;
    private const int OTHER_GROUP = 9102;
    private const int EMPTY_GROUP = 9103;
    private const int CLOSED_GROUP = 9104;
    private const int PRICE_GROUP = 9101;

    private static bool $arranged = false;

    private static function games(): array {
        return [
            'tma'        => 'evo5-0504013-0953_archive-3-team-tma',
            'survival'   => 'evo5-0504013-0954_archive-3-solo-survival',
            'bases'      => 'evo5-0504013-0957_archive-3-team-zakladny',
            'colours'    => 'evo5-0504011-0035_archive-3-team-apokalypsa',
            'unfinished' => 'evo5-0504011-0026_archive-3-team-csgo',
            'evo6'       => 'evo6-0602022-fs-0589-01-t-dm-13-bm',
        ];
    }

    public static function tearDownAfterClass(): void {
        if (self::$arranged) {
            DB::delete('price_groups', ['[id_price] = %i', self::PRICE_GROUP]);
            DB::delete(GameGroup::TABLE, ['[id_group] IN %in', [self::GROUP, self::OTHER_GROUP, self::EMPTY_GROUP, self::CLOSED_GROUP]]);
            self::$arranged = false;
        }
        self::destroyWorld();
    }

    protected function setUp(): void {
        parent::setUp();
        $this->world();
        if ( ! self::$arranged) {
            $this->arrange();
            self::$arranged = true;
        }
        self::clearCaches();
    }

    #[Group('golden')]
    #[Test]
    public function the_list_of_groups_shows_every_player_and_team_over_the_games_of_the_group(): void {
        PageGolden::page('groups/list', function (): array {
            $page = PageProbe::get('/gameGroups');
            self::assertSame(200, $page->status, $page->body);
            $this->assertQueries(PageGolden::unified() ? 440 : 489, $page);
            return $this->groupsData($this->json($page));
        });
    }

    #[Group('golden')]
    #[Test]
    public function the_list_of_all_groups_shows_the_closed_ones_too(): void {
        PageGolden::page('groups/all', function (): array {
            $page = PageProbe::get('/gameGroups?all=1');
            self::assertSame(200, $page->status, $page->body);
            $this->assertQueries(PageGolden::unified() ? 490 : 551, $page);
            $groups = $this->json($page);
            // The open groups are those of the other list: their order, and the closed one in full
            return [
                'order'  => array_column($groups, 'id'),
                'closed' => $this->groupsData(array_values(array_filter($groups, static fn (array $group): bool => $group['id'] === self::CLOSED_GROUP))),
            ];
        });
    }

    #[Group('golden')]
    #[Test]
    public function one_group_shows_its_players_and_what_they_paid(): void {
        PageGolden::page('groups/detail', function (): array {
            $page = PageProbe::get('/gameGroups/' . self::GROUP);
            self::assertSame(200, $page->status, $page->body);
            $this->assertQueries(PageGolden::unified() ? 105 : 143, $page);
            return $this->groupsData([$this->json($page)]);
        });
    }

    #[Group('golden')]
    #[Test]
    public function the_print_of_a_group_counts_the_games_every_player_has_played_and_paid(): void {
        PageGolden::page('groups/print', function (): array {
            $page = PageProbe::get('/gameGroups/' . self::GROUP . '/print');
            self::assertSame(200, $page->status, $page->body);
            $this->assertQueries(PageGolden::unified() ? 21 : 59, $page);
            $rows = [];
            foreach ($page->document->querySelectorAll('#group-detail-player-table tr') as $row) {
                assert($row instanceof Element);
                $rows[] = array_map(PageText::inline(...), PageText::elements($row));
            }
            return $rows;
        });
    }

    /**
     * With the unified tables one read of the games serves any number of groups. Most of the queries of the JSON pages
     * are asked by the game modes when they are written out, the same with either tables.
     */
    private function assertQueries(int $expected, PageProbe $page): void {
        self::assertCount($expected, $page->queries, implode("\n", $page->queries));
        if (PageGolden::unified()) {
            self::assertCount(1, preg_grep('/FROM `games` /', $page->queries) ?: [], implode("\n", $page->queries));
        }
    }

    /** @return array<array-key, mixed> */
    private function json(PageProbe $page): array {
        /** @var array<array-key, mixed> $data */
        $data = json_decode($page->body, true, flags: JSON_THROW_ON_ERROR);
        return $data;
    }

    /**
     * The groups with the codes of the world's games replaced, and every game mode written once: each player repeats it.
     *
     * The one approved difference of the unified tables: `player.id` is the row of the player's first game in the group,
     * and the rows of the new tables have numbers of their own. Nothing reads it.
     *
     * A team's player is the group's one, written a second time: only what the second writing adds is kept.
     *
     * @param array<array-key, mixed> $groups
     * @return array{modes: list<mixed>, groups: array<array-key, mixed>}
     */
    private function groupsData(array $groups): array {
        $modes = [];
        foreach ($groups as &$group) {
            foreach ($group['teams'] ?? [] as $id => $team) {
                foreach ($team['players'] as $name => $player) {
                    $listed = $group['players'][$name];
                    if (array_intersect_key($player, $listed) === $listed) {
                        $group['teams'][$id]['players'][$name] = ['as listed, and' => array_diff_key($player, $listed)];
                    }
                }
            }
        }
        unset($group);
        $this->compact($groups, $modes);
        return [
            'modes'  => array_map(static fn (string $mode): mixed => json_decode($mode, true, flags: JSON_THROW_ON_ERROR), array_keys($modes)),
            'groups' => $this->world()->anonymise($groups),
        ];
    }

    /**
     * @param array<array-key, mixed> $data
     * @param array<string, int> $modes
     */
    private function compact(array &$data, array &$modes): void {
        foreach ($data as $key => &$value) {
            if ( ! is_array($value)) {
                continue;
            }
            if ($key === 'mode') {
                $json = json_encode($value, JSON_THROW_ON_ERROR);
                $modes[$json] ??= count($modes);
                $value = $modes[$json];
                continue;
            }
            if ($key === 'player') {
                self::assertSame(['id', 'name', 'skill', 'vest'], array_keys($value));
                self::assertIsInt($value['id']);
                self::assertGreaterThan(0, $value['id']);
                unset($value['id']);
                continue;
            }
            $this->compact($value, $modes);
        }
    }

    private function arrange(): void {
        $world = $this->world();
        $groups = [
            self::GROUP        => ['Page test group', true, '2022-09-18 12:00:00'],
            self::OTHER_GROUP  => ['Page test other', true, '2022-09-18 13:00:00'],
            self::EMPTY_GROUP  => ['Page test empty', true, '2022-09-18 14:00:00'],
            self::CLOSED_GROUP => ['Page test closed', false, '2022-09-18 11:00:00'],
        ];
        foreach (['evo5_games', 'evo6_games'] as $table) {
            DB::update($table, ['id_group' => null], ['1 = 1']);
        }
        DB::delete(GameGroup::TABLE, ['1 = 1']);
        foreach ($groups as $id => [$name, $active, $created]) {
            DB::insert(GameGroup::TABLE, ['id_group' => $id, 'name' => $name, 'active' => $active, 'created_at' => $created]);
        }

        $in = static function (string $table, int $group, string ...$names) use ($world): void {
            DB::update($table, ['id_group' => $group], ['[code] IN %in', array_map($world->code(...), $names)]);
        };
        $in('evo5_games', self::GROUP, 'tma', 'survival', 'unfinished');
        $in('evo6_games', self::GROUP, 'evo6');
        $in('evo5_games', self::OTHER_GROUP, 'colours');
        $in('evo5_games', self::CLOSED_GROUP, 'bases');

        // The same people in several games, under one name with and without its accents
        $this->rename('tma', [0 => 'Tomáš', 1 => 'Žofie']);
        $this->rename('survival', [0 => 'Tomas', 1 => 'Zofie']);
        $this->rename('bases', [0 => 'Tomáš', 2 => 'Zofie']);
        $this->rename('evo6', [0 => 'Tomas']);

        DB::insert('price_groups', ['id_price' => self::PRICE_GROUP, 'name' => 'Page test price', 'price' => 15000, 'deleted' => false]);
        $group = GameGroup::get(self::GROUP);
        $group->setMeta(['payment' => ['Tomas' => new PlayerPayInfoDto('Tomáš', 3, 2, self::PRICE_GROUP)]]);
        self::assertTrue($group->save());
        ModelRepository::clearInstances();
    }

    /** @param array<int, string> $names New names of the players of a game, by their place among its vests */
    private function rename(string $game, array $names): void {
        $system = $game === 'evo6' ? 'evo6' : 'evo5';
        $ids = array_values(DB::query(
            'SELECT [p.id_player] FROM %n [p] JOIN %n [g] ON [g.id_game] = [p.id_game] WHERE [g.code] = %s ORDER BY [p.vest]',
            $system . '_players',
            $system . '_games',
            $this->world()->code($game),
        )->fetchPairs(null, 'id_player'));
        foreach ($names as $place => $name) {
            self::assertArrayHasKey($place, $ids, $game);
            DB::update($system . '_players', ['name' => $name], ['[id_player] = %i', $ids[$place]]);
        }
    }

    private static function clearCaches(): void {
        ModelRepository::clearInstances();
        $cache = App::getService('cache');
        assert($cache instanceof Cache);
        $cache->clean([NetteCache::All => true]);
    }
}
