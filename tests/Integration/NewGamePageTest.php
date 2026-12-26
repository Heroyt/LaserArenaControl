<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Http\Controllers\NewGame;
use Lsr\Caching\Cache;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use Nette\Caching\Storages\MemoryStorage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\InProcessClient;

/**
 * The props of the staff's "New game" page (`GET /`): the catalog of its form for one system.
 *
 * Needs the database installed (`bin/console install`), Redis and the built frontend (`dist/`, `pnpm build`); run with
 * `composer test:integration`. Everything is added inside a transaction that is rolled back.
 */
final class NewGamePageTest extends TestCase
{
    private int $system;
    private int $gladiator;
    private int $barvicky;
    private int $table;
    private int $freeTable;
    private int $group;
    private int $price;

    protected function setUp(): void {
        if ( ! is_file(ROOT . 'dist/vite/.vite/manifest.json')) {
            self::markTestSkipped('The page needs the built frontend (pnpm build).');
        }
        self::forget();
        DB::getConnection()->begin();
        // Only what the test adds is listed.
        foreach (['tables', 'game_groups', 'music', 'price_groups'] as $table) {
            DB::delete($table, ['1=1']);
        }
        $this->system = $this->add('systems', ['name' => 'Props arena', 'type' => 'evo6', 'default' => 0, 'active' => 1]);
        foreach ([1 => ['broken', 'gun', 'Uvolněný kabel'], 2 => ['ok', 'vest', null]] as $number => [$status, $type, $info]) {
            $this->add('system_vests', ['id_system' => $this->system, 'vest_num' => $number, 'status' => $status, 'type' => $type, 'info' => $info]);
        }
        $this->gladiator = $this->add('game_modes', ['name' => 'Gladiator', 'type' => 'SOLO', 'systems' => 'evo6', 'teams' => '["1"]', 'active' => 1]);
        $barvicky = DB::select('game_modes', '[id_mode]')->where('[name] = %s', 'Barvičky')->fetchSingle();
        self::assertIsInt($barvicky);
        $this->barvicky = $barvicky;
        $variation = $this->add('game_modes_variations', ['name' => 'Miny']);
        foreach (['Ano' => '-BM', 'Ne' => ''] as $value => $suffix) {
            DB::insert('game_modes_variations_values', [
                'id_variation' => $variation,
                'id_mode'      => 1,
                'value'        => $value,
                'suffix'       => $suffix,
                'order'        => $suffix === '' ? 0 : 1,
            ]);
        }
        $music = [
            ['Rock B', 'Rock', 2],
            ['Ticho', '', 1],
            ['Rock A', 'Rock', 3],
            ['Skrytá', 'Rock', 4],
        ];
        foreach ($music as [$name, $group, $order]) {
            $this->add('music', ['name' => $name, 'group' => $group, 'order' => $order, 'public' => $name === 'Skrytá' ? 0 : 1]);
        }
        $this->price = $this->add('price_groups', ['name' => 'Adult', 'price' => 12_050, 'deleted' => 0]);
        $this->add('price_groups', ['name' => 'Old', 'price' => 9_000, 'deleted' => 1]);
        $this->group = $this->add('game_groups', ['name' => 'Testers', 'active' => 1]);
        $this->add('game_groups', ['name' => 'Gone', 'active' => 0]);
        $this->freeTable = $this->add('tables', ['name' => '10', 'grid_col' => 2]);
        $this->table = $this->add('tables', ['name' => '9', 'id_group' => $this->group, 'grid_width' => 2]);
        ModelRepository::clearInstances();
    }

    protected function tearDown(): void {
        DB::getConnection()->rollback();
        self::forget();
    }

    #[Test]
    public function the_props_are_the_catalog_of_the_form(): void {
        $props = $this->props('/?system=' . $this->system);

        self::assertSame($this->system, $props['system']);
        self::assertContains(['id' => $this->system, 'name' => 'Props arena'], $props['systems']);
        self::assertSame(
            [[1, 'gun', 'broken', 'Uvolněný kabel'], [2, 'vest', 'ok', '']],
            array_map(static fn (array $vest): array => [$vest['num'], $vest['type'], $vest['status'], $vest['info']], $props['vests']),
        );
        self::assertSame(range(0, 5), array_column($props['teams'], 'key'));
        self::assertSame('Červený tým', $props['teams'][0]['defaultName']);
        self::assertMatchesRegularExpression('/^#[0-9a-f]{3,6}$/i', $props['teams'][0]['textColor']);

        $modes = array_column($props['modes'], null, 'id');
        // The modes' own rules reach the form (the Latte page lost them).
        self::assertSame('gladiator', $modes[$this->gladiator]['script']);
        self::assertSame('barvicky', $modes[$this->barvicky]['script']);
        self::assertSame('', $modes[1]['script']);
        // Solo T.M.A. loads everybody into the red team, though the seeded mode allows every colour.
        $tmaSolo = array_column($props['modes'], null, 'name')['T.M.A - solo'];
        self::assertSame([0, range(0, 5)], [$tmaSolo['loadTeam'], $tmaSolo['teams']]);
        self::assertNull($modes[1]['loadTeam']);
        self::assertSame([1], $modes[$this->gladiator]['teams']);
        self::assertSame(range(0, 5), $modes[1]['teams']);
        self::assertSame(
            [['name' => 'Miny', 'values' => [['suffix' => '', 'label' => 'Ne'], ['suffix' => '-BM', 'label' => 'Ano']]]],
            array_map(static fn (array $v): array => ['name' => $v['name'], 'values' => $v['values']], $modes[1]['variations']),
        );
        self::assertSame([], $modes[$this->gladiator]['variations']);

        // Music in the arena's order; a mode without a group has none.
        self::assertSame(
            [['Ticho', null], ['Rock B', 'Rock'], ['Rock A', 'Rock'], ['Skrytá', 'Rock']],
            array_map(static fn (array $m): array => [$m['name'], $m['group']], $props['music']),
        );
        // The overview shows public music only.
        self::assertSame(
            [['Ticho', ['Ticho']], ['Rock', ['Rock B', 'Rock A']]],
            array_map(static fn (array $c): array => [$c['group'], array_column($c['modes'], 'name')], $props['musicCards']),
        );

        self::assertSame([['id' => $this->group, 'name' => 'Testers']], $props['groups']);
        self::assertSame(
            [['9', $this->group, 2], ['10', null, 1]],
            array_map(static fn (array $t): array => [$t['name'], $t['groupId'], $t['grid']['width']], $props['tables']),
        );
        self::assertSame($this->table, $props['tables'][0]['id']);
        self::assertSame($this->freeTable, $props['tables'][1]['id']);
        self::assertNull($props['game']);
        // A deleted price category stays for the players who have it.
        self::assertSame([['id' => $this->price, 'name' => 'Adult', 'price' => 120.5]], $props['priceGroups']);
        self::assertSame(['Adult', 'Old'], array_column($props['allPriceGroups'], 'name'));
        self::assertSame(['control', 'preparedGames', 'gates', 'packs'], array_keys($props['features']));
        self::assertSame([1, 2, 3, 4, 5], array_keys($props['printUrls']));
        self::assertStringContainsString('/results/last/print/cs_CZ/3/', $props['printUrls'][3]);
    }

    /** The list is cached without an expiry, and an update does not empty the cache: its shape is in the key. */
    #[Test]
    public function a_mode_list_cached_by_the_version_before_does_not_reach_the_page(): void {
        $original = App::getService('cache');
        assert($original instanceof Cache);
        $cache = new Cache(new MemoryStorage(), null, false);
        // The key and the shape of the version before: no `loadTeam`.
        $cache->save('newGame-evo6-cs_CZ-modes', [['id' => 1, 'name' => 'Stale', 'type' => 'SOLO']]);
        self::useCache($cache);
        try {
            $modes = $this->props('/?system=' . $this->system)['modes'];
        } finally {
            self::useCache($original);
        }

        self::assertNotContains('Stale', array_column($modes, 'name'));
        self::assertArrayHasKey('loadTeam', $modes[0]);
    }

    #[Test]
    public function a_game_code_nobody_has_leaves_the_form_to_the_browser(): void {
        self::assertNull($this->props('/?system=' . $this->system . '&game=nobody')['game']);
    }

    /** The application's cache from the next request on. */
    private static function useCache(Cache $cache): void {
        $container = App::getContainer();
        $container->removeService('cache');
        $container->addService('cache', $cache);
        // A controller made before holds the cache it was given.
        foreach ($container->findByType(NewGame::class) as $name) {
            $container->removeService($name);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function props(string $path): array {
        $response = InProcessClient::send('GET', $path, headers: ['X-Requested-With' => null, 'Accept' => 'text/html']);
        self::assertSame(200, $response->getStatusCode());
        preg_match('~type="application/json">(.*?)</script>~s', (string) $response->getBody(), $script);
        $data = json_decode($script[1] ?? '', true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame('NewGame', $data['component']);
        return $data['props'];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function add(string $table, array $row): int {
        DB::insert($table, $row);
        return DB::getInsertId();
    }

    private static function forget(): void {
        $cache = App::getService('cache');
        assert($cache instanceof Cache);
        $cache->clean([Cache::All => true]);
        ModelRepository::clearInstances();
        App::getInstance()->session->delete('active_lg_system');
    }
}
