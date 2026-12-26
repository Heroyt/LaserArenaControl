<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Game\Application\LegacyFormat\LegacyGameData;
use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameReader;
use App\GameModels\Factory\GameFactory;
use Dibi\Event;
use Lsr\Db\DB;
use Lsr\LgDomain\Game\GameType;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Serializer;
use Tests\Support\LigaPayloadWorld;
use Tests\Support\Pages\UsesPageWorld;

/**
 * The legacy JSON built from migrated games against the JSON of the legacy models of the same games, byte for byte.
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:db`.
 */
final class LegacyGameDataTest extends TestCase
{
    use UsesPageWorld;

    /** @return array<string, string> */
    private static function games(): array {
        return LigaPayloadWorld::GAMES;
    }

    #[Test]
    public function a_migrated_game_has_the_json_of_its_legacy_model(): void {
        $world = $this->world();
        $serializer = App::getService('symfony.serializer');
        self::assertInstanceOf(Serializer::class, $serializer);
        $db = DB::getConnection();
        $db->begin();
        try {
            LigaPayloadWorld::arrange($world);
            $legacy = [];
            foreach (array_keys(LigaPayloadWorld::GAMES) as $name) {
                LigaPayloadWorld::forget();
                $game = GameFactory::getByCode($world->code($name));
                self::assertNotNull($game, $name);
                $legacy[$name] = $serializer->serialize($game, 'json');
            }

            LigaPayloadWorld::migrate();
            $reader = App::getServiceByType(GameReader::class);
            $data = App::getServiceByType(LegacyGameData::class);
            self::assertNotNull($reader);
            self::assertNotNull($data);
            foreach ($legacy as $name => $expected) {
                LigaPayloadWorld::forget();
                $stored = $reader->byCode($world->code($name));
                self::assertNotNull($stored, $name);

                self::assertSame($expected, $serializer->serialize($data->of($stored), 'json'), $name);
                if ($name === 'evo6-no-team') {
                    // The migration made it solo (D-149); the legacy type is what the JSON keeps
                    self::assertSame(GameType::Solo, $stored->game->type);
                }
            }

            // Every game at once reads what is beside them once: no more queries than the one game with the most
            LigaPayloadWorld::forget();
            $stored = $reader->find(new GameFilter());
            $queries = [];
            $listener = static function (Event $event) use (&$queries): void {
                if (($event->type & Event::QUERY) !== 0) {
                    $queries[] = $event->sql;
                }
            };
            $db->connection->onEvent[] = $listener;
            $together = $data->ofAll($stored);
            array_pop($db->connection->onEvent);
            foreach ($together as $index => $json) {
                $name = array_search($stored[$index]->game->code, array_map($world->code(...), array_combine(array_keys($legacy), array_keys($legacy))), true);
                self::assertSame($legacy[$name], $serializer->serialize($json, 'json'), $name . ' among all');
            }

            // What is beside the games is read once for all of them
            foreach (['game_legacy_ids', 'table_games', 'tournament_games', 'tournament_teams', 'tournament_players', 'FROM players', 'FROM music', 'FROM tables', 'FROM game_groups', 'game_legacy_modes'] as $table) {
                self::assertCount(1, array_filter($queries, static fn (string $query): bool => str_contains(str_replace('`', '', $query), $table)), $table . "\n" . implode("\n", $queries));
            }
        } finally {
            $db->rollback();
            LigaPayloadWorld::forget();
        }
    }

    /**
     * The one difference the data gives: the unified tables keep no remaining lives of games before April 2025 (D-144),
     * so the JSON of such a game says 0 where the legacy row may hold a value.
     */
    #[Test]
    public function a_game_from_before_april_2025_has_no_remaining_lives(): void {
        $world = $this->world();
        $serializer = App::getService('symfony.serializer');
        self::assertInstanceOf(Serializer::class, $serializer);
        $db = DB::getConnection();
        $db->begin();
        try {
            LigaPayloadWorld::forget();
            $game = GameFactory::getByCode($world->code('evo5-bases'));
            self::assertNotNull($game);
            self::assertLessThan('2025-04-01', $game->start?->format('Y-m-d'));
            $legacy = $serializer->serialize($game, 'json');
            self::assertMatchesRegularExpression('/"livesRest":[1-9]/', $legacy);

            LigaPayloadWorld::migrate();
            $stored = App::getServiceByType(GameReader::class)?->byCode($world->code('evo5-bases'));
            $data = App::getServiceByType(LegacyGameData::class);
            self::assertNotNull($stored);
            self::assertNotNull($data);

            self::assertSame(
                preg_replace('/"livesRest":\d+/', '"livesRest":0', $legacy),
                $serializer->serialize($data->of($stored), 'json'),
            );
        } finally {
            $db->rollback();
            LigaPayloadWorld::forget();
        }
    }

    /** What the legacy model made of an empty column: 0, false or an empty string, not its default. */
    #[Test]
    public function empty_columns_are_sent_as_the_legacy_model_read_them(): void {
        $world = $this->world();
        $serializer = App::getService('symfony.serializer');
        self::assertInstanceOf(Serializer::class, $serializer);
        $db = DB::getConnection();
        $db->begin();
        try {
            $id = (int) $world->game('evo5-bases')->id;
            DB::query('UPDATE [evo5_games] SET [start] = %s, [end] = %s WHERE [id_game] = %i', '2026-05-01 10:00:00', '2026-05-01 10:15:00', $id);
            DB::update('evo5_games', ['lives' => null, 'ammo' => null, 'respawn' => null, 'allow_friendly_fire' => null, 'file_number' => null, 'mode_name' => null], ['[id_game] = %i', $id]);
            LigaPayloadWorld::forget();
            $game = GameFactory::getByCode($world->code('evo5-bases'));
            self::assertNotNull($game);
            $legacy = $serializer->serialize($game, 'json');

            LigaPayloadWorld::migrate();
            $stored = App::getServiceByType(GameReader::class)?->byCode($world->code('evo5-bases'));
            $data = App::getServiceByType(LegacyGameData::class);
            self::assertNotNull($stored);
            self::assertNotNull($data);

            self::assertSame($legacy, $serializer->serialize($data->of($stored), 'json'));
        } finally {
            $db->rollback();
            LigaPayloadWorld::forget();
        }
    }

    #[Test]
    public function players_are_grouped_for_accounts_as_in_the_json_when_a_team_lost_its_colour(): void {
        $world = $this->world();
        $db = DB::getConnection();
        $db->begin();
        try {
            $id = (int) $world->game('evo5-team')->id;
            $teams = DB::select('evo5_teams', '[id_team]')->where('[id_game] = %i', $id)->orderBy('[id_team]')->fetchPairs(cache: false);
            // Two teams with players and one colour: the migration keeps one colour
            DB::update('evo5_teams', ['color' => 1], ['[id_game] = %i', $id]);
            foreach (array_values($teams) as $team) {
                $vest = DB::select('evo5_players', 'MIN([vest])')->where('[id_team] = %i', $team)->fetchSingle(false);
                DB::update('evo5_players', ['name' => 'Twin'], ['[id_game] = %i AND [vest] = %i', $id, $vest]);
            }
            LigaPayloadWorld::migrate();
            $stored = App::getServiceByType(GameReader::class)?->byCode($world->code('evo5-team'));
            $data = App::getServiceByType(LegacyGameData::class);
            self::assertNotNull($stored);
            self::assertNotNull($data);

            /** @var array<int,array{vests?:list<int>}> $players */
            $players = $data->of($stored)['players'];
            $entries = [];
            foreach ($players as $vest => $player) {
                $entries[$vest] = $player['vests'] ?? [$vest];
            }
            self::assertEquals($entries, $data->entries($stored));
            self::assertContains(2, array_map(count(...), $entries));
        } finally {
            $db->rollback();
            LigaPayloadWorld::forget();
        }
    }
}
