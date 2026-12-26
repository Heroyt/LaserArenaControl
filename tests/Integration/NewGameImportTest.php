<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\GameModels\Factory\GameFactory;
use Lsr\Core\App;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Serializer;
use Tests\Support\InProcessClient;
use Tests\Support\Pages\UsesPageWorld;

/**
 * `GET /?game=<code>` (the "+" of the Games list): the stored game the form imports, with a registered player, a group and a
 * table. The Latte page wrote it with the application's serializer (`|json`), so the form's fields must read as that did.
 *
 * Needs a throwaway database without games, Redis and the built frontend; run with `composer test:integration`.
 */
final class NewGameImportTest extends TestCase
{
    use UsesPageWorld;

    /** What the form reads of a game and of its players (`GameImport`, `ImportedPlayer`). */
    private const array GAME = ['code', 'playerCount', 'mode', 'players', 'teams', 'music', 'group', 'table', 'playlist'];
    private const array PLAYER = ['name', 'vest', 'color', 'skill', 'vip', 'birthday', 'code'];

    private static function games(): array {
        return [
            'evo5-team' => 'evo5-0504013-0953_archive-3-team-tma',
            'evo5-solo' => 'evo5-0504013-0954_archive-3-solo-survival',
            'evo6-team' => 'evo6-0602022-fs-0589-01-t-dm-13-bm',
            'evo6-solo' => 'evo6-0602022-fs-0174-02-s-dm-bm',
        ];
    }

    public static function stored(): iterable {
        foreach (array_keys(self::games()) as $name) {
            yield $name => [$name];
        }
    }

    protected function setUp(): void {
        if ( ! is_file(ROOT . 'dist/vite/.vite/manifest.json')) {
            self::markTestSkipped('The page needs the built frontend (pnpm build).');
        }
        $this->world();
        DB::getConnection()->begin();
    }

    protected function tearDown(): void {
        DB::getConnection()->rollback();
        ModelRepository::clearInstances();
    }

    #[Test]
    #[DataProvider('stored')]
    public function a_stored_game_reaches_the_form_as_the_old_page_wrote_it(string $name): void {
        $code = $this->world()->code($name);
        $system = str_starts_with($name, 'evo6') ? 'evo6' : 'evo5';
        [$group, $table] = $this->registered($system, $code);

        $response = InProcessClient::send('GET', '/?game=' . $code, headers: ['X-Requested-With' => null, 'Accept' => 'text/html']);
        self::assertSame(200, $response->status, $response->body);
        self::assertSame(1, preg_match('#<script data-page="app" type="application/json">(.*?)</script>#s', $response->body, $match));
        $game = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR)['props']['game'];

        ModelRepository::clearInstances();
        /** @var Serializer $serializer */
        $serializer = App::getService('symfony.serializer');
        $before = json_decode($serializer->serialize(GameFactory::getByCode($code), 'json'), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame($this->read($before), $this->read($game));
        self::assertSame($code, $game['code']);
        self::assertNotEmpty($game['players']);
        self::assertContains('1-ABCDE', array_column($game['players'], 'code'));
        self::assertSame($group, $game['group']['id']);
        self::assertSame($table, $game['table']['id']);
        self::assertSame(str_ends_with($name, 'team'), [] !== $game['teams']);
    }

    /**
     * Gives the game a group, a table and a player of a registered user.
     *
     * @return array{int, int} The group and the table
     */
    private function registered(string $system, string $code): array {
        DB::insert('game_groups', ['name' => 'Imported group', 'active' => 1]);
        $group = DB::getInsertId();
        DB::insert('tables', ['name' => '7', 'grid_col' => 1, 'grid_row' => 1, 'id_group' => $group]);
        $table = DB::getInsertId();
        DB::insert('players', ['code' => '1-ABCDE', 'nickname' => 'Registered', 'email' => 'registered@example.test']);
        $user = DB::getInsertId();
        DB::update($system . '_games', ['id_group' => $group, 'id_table' => $table], ['[code] = %s', $code]);
        $game = DB::select($system . '_games', '[id_game]')->where('[code] = %s', $code)->fetchSingle(false);
        $player = DB::select($system . '_players', '[id_player]')->where('[id_game] = %i', $game)->fetchSingle(false);
        DB::update($system . '_players', ['id_user' => $user], ['[id_player] = %i', $player]);
        ModelRepository::clearInstances();
        return [$group, $table];
    }

    /**
     * @param array<string, mixed> $game
     *
     * @return array<string, mixed>
     */
    private function read(array $game): array {
        $read = array_intersect_key($game, array_flip(self::GAME));
        $read['players'] = array_map(
            static fn (array $player): array => array_intersect_key($player, array_flip(self::PLAYER))
                + ['code' => $player['user']['code'] ?? null],
            $read['players'],
        );
        ksort($read);
        return $read;
    }
}
