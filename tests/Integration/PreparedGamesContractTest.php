<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Http\Controllers\PreparedGames;
use App\Models\System;
use DateTimeImmutable;
use Lsr\Caching\Cache;
use Lsr\Db\DB;
use Lsr\Orm\Exceptions\ModelNotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\InProcessClient;

/**
 * The contract with the FUNSPACE venue backend (`funspace-nfc`, `backend/app/services/laser.py`): the prepared games
 * it sends with `POST /prepared` and reads back with `GET /prepared`.
 *
 * The request bodies are the ones its `build_game()` produces (`tests/Fixtures/PreparedGames/`). The requests go
 * through the real application: router, controller, command bus, handler, the `prepared_games` table, serializer.
 * Changing a `GameLoadData` field name, the route or the response shape breaks them.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`.
 * Only the games this test creates are removed again.
 */
final class PreparedGamesContractTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../Fixtures/PreparedGames/';

    /** The system the fixtures send: the "Evo5" system the installer seeds. */
    private const int FIXTURE_SYSTEM_ID = 1;

    private int $lastExistingGameId = 0;

    /**
     * @return iterable<string, array{string}>
     */
    public static function fixtures(): iterable {
        $files = glob(self::FIXTURES . '*.json');
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            yield basename($file, '.json') => [basename($file)];
        }
    }

    protected function setUp(): void {
        try {
            System::get(self::FIXTURE_SYSTEM_ID);
        } catch (ModelNotFoundException) {
            self::fail('System ' . self::FIXTURE_SYSTEM_ID . ' is missing: run `php bin/console install` on the test database.');
        }
        $this->lastExistingGameId = (int)(DB::select(PreparedGames::TABLE, 'MAX(id_game)')->fetchSingle(false) ?? 0);
    }

    protected function tearDown(): void {
        DB::delete(PreparedGames::TABLE, ['id_game > %i', $this->lastExistingGameId]);
        $cache = App::getService('cache');
        assert($cache instanceof Cache);
        $cache->clean([Cache::Tags => PreparedGames::CACHE_TAGS]);
    }

    #[Test]
    #[DataProvider('fixtures')]
    public function a_game_the_backend_sends_is_stored_and_listed_with_what_it_sent(string $fixture): void {
        $body = self::fixture($fixture);

        $response = self::post($body);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['message' => 'Success'], self::json($response));

        $games = $this->newGames();
        self::assertCount(1, $games);
        $game = $games[0];
        self::assertIsInt($game['id_game']);
        self::assertSame('prepared', $game['type']);
        self::assertTrue($game['active']);

        $sent = self::decode($body);
        $data = $game['data'];
        self::assertSame($sent['playerCount'], $data['playerCount']);
        self::assertSame(array_keys($sent['players']), array_keys($data['players']));
        foreach ($sent['players'] as $vest => $player) {
            self::assertSame($player['name'], $data['players'][$vest]['name']);
            self::assertSame($player['vest'], $data['players'][$vest]['vest']);
            self::assertSame($player['teamNum'], $data['players'][$vest]['teamNum']);
            self::assertSame($player['color'], $data['players'][$vest]['color']);
            self::assertSame($player['vip'], $data['players'][$vest]['vip']);
        }
        self::assertSame($sent['mode']['id'] ?? 0, $data['mode']['id']);
        self::assertSame($sent['mode']['name'] ?? '', $data['mode']['name']);
        self::assertSame($sent['group']['id'] ?? null, $data['group']['id'] ?? null);
        self::assertSame($sent['group']['name'] ?? null, $data['group']['name'] ?? null);
    }

    #[Test]
    public function the_players_are_listed_by_vest_number(): void {
        self::post(self::fixture('players-no-group.json'));

        $players = $this->newGames()[0]['data']['players'];

        // Keyed by vest (not renumbered), so the operator's "Nahrát" assigns each player to the right vest.
        self::assertSame([1, 7, 12], array_keys($players));
        self::assertSame('Jana', $players[1]['name']);
        self::assertSame('Pavel', $players[7]['name']);
        self::assertSame('Kuba', $players[12]['name']);
        self::assertSame([1, 7, 12], array_column($players, 'vest'));
        // The backend sends everyone in one colour: `color` assigns the team, `teamNum` colours the list badge.
        foreach ($players as $player) {
            self::assertSame(2, $player['color']);
            self::assertSame(2, $player['teamNum']);
            self::assertFalse($player['vip']);
        }
    }

    #[Test]
    public function a_game_the_new_game_page_sends_keeps_what_its_form_holds(): void {
        // The export of the page (and of /public): stars, birthday, hidden results and the table belong to the game.
        self::post((string) json_encode([
            'playerCount' => 2,
            'mode'        => ['id' => 5, 'name' => 'Barvičky', 'type' => 'TEAM', 'variations' => ['1' => '-BM']],
            'music'       => ['id' => 9],
            'players'     => [
                '1' => ['name' => 'Jana', 'vest' => 1, 'vip' => false, 'birthday' => true, 'teamNum' => null, 'color' => null, 'skill' => 3, 'rating' => 420, 'code' => 'a'],
                '2' => ['name' => 'Pavel', 'vest' => 2, 'vip' => false, 'birthday' => false, 'teamNum' => null, 'color' => null, 'skill' => 1, 'code' => ''],
            ],
            'teams'       => [],
            'hideResults' => true,
            'hiddenTeams' => true,
            'table'       => ['id' => 2, 'name' => '2'],
            'system'      => self::FIXTURE_SYSTEM_ID,
        ], JSON_THROW_ON_ERROR));

        $data = $this->newGames()[0]['data'];

        self::assertSame([3, 1], array_column($data['players'], 'skill'));
        self::assertSame([true, false], array_column($data['players'], 'birthday'));
        self::assertEquals(420, $data['players'][1]['rating']);
        self::assertArrayNotHasKey('rating', $data['players'][2]);
        self::assertTrue($data['hideResults']);
        self::assertTrue($data['hiddenTeams']);
        self::assertSame(['id' => 2, 'name' => '2'], $data['table']);
    }

    #[Test]
    public function fields_stored_with_another_type_are_read_as_far_as_they_can_be(): void {
        // Nothing checked these fields while they were left out of the list: a game holds what its sender put there.
        self::post((string) json_encode([
            'playerCount' => 3,
            'players'     => [
                '1' => ['name' => 'Jana', 'vest' => 1, 'birthday' => 1, 'skill' => 2.5, 'rating' => 125.5],
                '2' => ['name' => 'Pavel', 'vest' => 2, 'birthday' => '0', 'skill' => '3', 'rating' => '420'],
                '3' => ['name' => 'Kuba', 'vest' => 3, 'birthday' => 'maybe', 'skill' => 'many', 'rating' => ['x']],
            ],
            'hideResults' => '1',
            'hiddenTeams' => 0,
            'table'       => 2,
            'system'      => self::FIXTURE_SYSTEM_ID,
        ], JSON_THROW_ON_ERROR));

        $data = $this->newGames()[0]['data'];

        self::assertTrue($data['players'][1]['birthday']);
        self::assertFalse($data['players'][2]['birthday']);
        self::assertSame(3, $data['players'][1]['skill']);
        self::assertSame(3, $data['players'][2]['skill']);
        self::assertSame(125.5, $data['players'][1]['rating']);
        self::assertEquals(420, $data['players'][2]['rating']);
        // What cannot be read is left out, as if it was never sent.
        self::assertSame([], array_intersect(['birthday', 'skill', 'rating'], array_keys($data['players'][3])));
        self::assertTrue($data['hideResults']);
        self::assertFalse($data['hiddenTeams']);
        self::assertSame(['id' => 2, 'name' => ''], $data['table']);
    }

    #[Test]
    public function a_game_that_cannot_be_read_does_not_take_the_list_down(): void {
        self::post(self::fixture('single-player.json'));
        self::post('{"playerCount": 1, "players": "nobody", "system": 1}');
        DB::insert(PreparedGames::TABLE, ['datetime' => new DateTimeImmutable(), 'data' => '{damaged', 'type' => 'prepared', 'active' => 1]);

        $games = $this->newGames();

        self::assertCount(1, $games);
        self::assertSame('Jana', $games[0]['data']['players'][1]['name']);
    }

    #[Test]
    public function a_game_the_backend_sends_is_listed_without_the_fields_it_does_not_send(): void {
        self::post(self::fixture('players-no-group.json'));

        $data = $this->newGames()[0]['data'];

        self::assertSame(
            [],
            array_intersect(['hideResults', 'hiddenTeams', 'table'], array_keys($data)),
        );
        foreach ($data['players'] as $player) {
            self::assertSame([], array_intersect(['skill', 'birthday', 'rating'], array_keys($player)));
        }
    }

    #[Test]
    public function the_system_is_stored_with_the_game(): void {
        self::post(self::fixture('single-player.json'));

        $game = $this->newGames()[0];

        self::assertSame(self::FIXTURE_SYSTEM_ID, $game['system']['id']);
        self::assertSame('evo5', $game['system']['type']);
        self::assertArrayNotHasKey('system', $game['data'], 'The system belongs to the game, not to its load data.');
    }

    #[Test]
    public function a_game_without_a_system_is_stored_for_no_system(): void {
        $response = self::post(self::fixture('no-system.json'));

        self::assertSame(200, $response->getStatusCode());
        $game = $this->newGames()[0];
        // It then shows in every system's list of prepared games.
        self::assertNull($game['system']);
        self::assertSame(['Jana', 'Pavel'], array_column($game['data']['players'], 'name'));
    }

    #[Test]
    public function an_empty_mode_is_stored_as_a_mode_object(): void {
        $response = self::post(self::fixture('empty-mode.json'));

        self::assertSame(200, $response->getStatusCode());
        $mode = $this->newGames()[0]['data']['mode'];
        // A missing or null mode hides every later prepared game in the operator's list: it must stay an object.
        self::assertIsArray($mode);
        self::assertSame(0, $mode['id']);
        self::assertSame('', $mode['name']);
    }

    #[Test]
    public function a_mode_sent_by_name_only_is_listed_with_that_name_and_no_id(): void {
        $response = self::post(self::fixture('mode-name-only.json'));

        self::assertSame(200, $response->getStatusCode());
        $mode = $this->newGames()[0]['data']['mode'];
        // "Nahrát" then picks the mode by an exact name match; without one it keeps LAC's first mode.
        self::assertSame(0, $mode['id']);
        self::assertSame('Team deathmatch', $mode['name']);
    }

    #[Test]
    public function a_mode_sent_by_id_only_is_listed_with_that_id_and_an_empty_name(): void {
        $response = self::post(self::fixture('mode-id-only.json'));

        self::assertSame(200, $response->getStatusCode());
        $mode = $this->newGames()[0]['data']['mode'];
        self::assertSame(5, $mode['id']);
        self::assertSame('', $mode['name']);
    }

    #[Test]
    public function a_new_group_is_sent_by_name_with_the_id_minus_one(): void {
        self::post(self::fixture('new-group-by-name.json'));

        $game = $this->newGames()[0];

        self::assertSame(['id' => -1, 'name' => 'Sobota 17:00, Narozeniny Novákovi'], $game['data']['group']);
    }

    #[Test]
    public function a_group_name_the_backend_cut_to_100_characters_is_kept_whole(): void {
        $body = self::fixture('group-name-truncated-to-100.json');
        $sentName = self::decode($body)['group']['name'];
        // Several group names joined by ", " (134 characters) that `build_game()` cut to 100.
        self::assertSame(100, mb_strlen($sentName));

        $response = self::post($body);

        self::assertSame(200, $response->getStatusCode());
        $group = $this->newGames()[0]['data']['group'];
        self::assertSame(-1, $group['id']);
        self::assertSame($sentName, $group['name']);
        self::assertSame(100, mb_strlen($group['name']));
    }

    #[Test]
    public function a_game_without_a_group_lists_none(): void {
        self::post(self::fixture('players-no-group.json'));

        self::assertNull($this->newGames()[0]['data']['group']);
    }

    #[Test]
    public function names_with_diacritics_and_longer_than_the_console_allows_are_kept_whole(): void {
        self::post(self::fixture('diacritics-long-names.json'));

        $game = $this->newGames()[0];

        self::assertSame(
            ['Příliš Žluťoučký Kůň', 'Ďábelské Ódy Úžasné', 'Zoë Ångström-Łukasz'],
            array_column($game['data']['players'], 'name'),
        );
        foreach ($game['data']['players'] as $player) {
            self::assertGreaterThan(12, mb_strlen($player['name']));
        }
        self::assertSame('Škola Řevnice-Čeňkov', $game['data']['group']['name']);
    }

    #[Test]
    public function a_game_sent_after_the_list_was_read_is_listed_at_once(): void {
        // The backend's connection test reads the list; the game it sends next must not be hidden by that cached read.
        self::assertSame([], $this->newGames());

        self::post(self::fixture('single-player.json'));

        self::assertCount(1, $this->newGames());
    }

    #[Test]
    public function every_sent_game_stays_listed_as_a_game_of_its_own(): void {
        self::post(self::fixture('single-player.json'));
        self::post(self::fixture('players-no-group.json'));

        $games = $this->newGames();

        self::assertCount(2, $games);
        self::assertNotSame($games[0]['id_game'], $games[1]['id_game']);
        self::assertSame([1, 3], [$games[0]['data']['playerCount'], $games[1]['data']['playerCount']]);
    }

    #[Test]
    public function a_body_that_cannot_be_stored_answers_500_and_stores_nothing(): void {
        // 1e999 is valid JSON, but PHP reads it as INF, which cannot be written back as JSON.
        $response = self::post('{"playerCount":1e999,"mode":{},"players":{}}');

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(
            ['type' => 'internal_error', 'title' => 'Failed to save prepared game'],
            self::json($response),
        );
        self::assertSame([], $this->newGames());
    }

    #[Test]
    public function the_list_answers_200_with_a_json_array_for_the_backends_connection_test(): void {
        $response = InProcessClient::send('GET', '/prepared');

        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
        self::assertTrue(array_is_list(self::json($response)));
    }

    /**
     * The games added since the test started, oldest first.
     *
     * @return list<array<string,mixed>>
     */
    private function newGames(): array {
        $games = array_values(array_filter(
            self::json(InProcessClient::send('GET', '/prepared')),
            fn (array $game): bool => $game['id_game'] > $this->lastExistingGameId,
        ));
        usort($games, static fn (array $a, array $b): int => $a['id_game'] <=> $b['id_game']);
        return $games;
    }

    private static function post(string $body): ResponseInterface {
        return InProcessClient::send('POST', '/prepared', $body);
    }

    private static function fixture(string $name): string {
        $body = file_get_contents(self::FIXTURES . $name);
        self::assertIsString($body);
        return $body;
    }

    /**
     * @return array<mixed>
     */
    private static function json(ResponseInterface $response): array {
        return self::decode((string)$response->getBody());
    }

    /**
     * @return array<mixed>
     */
    private static function decode(string $json): array {
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        return $data;
    }
}
