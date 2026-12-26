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
            $data->ofAll($stored);
            array_pop($db->connection->onEvent);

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
}
