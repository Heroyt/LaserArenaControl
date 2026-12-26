<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Services\LaserLiga\StoredGameSender;
use Generator;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Spiral\RoadRunner\Metrics\Metrics;
use Tests\Support\LigaPayloadWorld;
use Tests\Support\LigaStub;
use Tests\Support\Pages\PageGolden;
use Tests\Support\Pages\UsesPageWorld;

/**
 * What LaserLiga is asked and sent for a game, recorded from the legacy models and compared in the second run with what
 * the unified tables give. Evo5 and Evo6, team and solo, linked players, accounts (stored and named by LaserLiga), a
 * group, a tournament match, a table, music. LAC keeps no photos of a game, so no request carries any.
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:db`.
 */
final class LigaPayloadTest extends TestCase
{
    use UsesPageWorld;

    /** @return array<string, string> */
    private static function games(): array {
        return LigaPayloadWorld::GAMES;
    }

    /** @return Generator<string, array{string}> */
    public static function names(): Generator {
        foreach (array_keys(LigaPayloadWorld::GAMES) as $name) {
            yield $name => [$name];
        }
    }

    #[Test]
    #[Group('golden')]
    #[DataProvider('names')]
    public function a_game_is_sent_as_it_was(string $name): void {
        $world = $this->world();
        $stub = LigaStub::start($this->createStub(Metrics::class));
        $db = DB::getConnection();
        $db->begin();
        try {
            LigaPayloadWorld::arrange($world);
            // LaserLiga names an account for one vest of every game: a stored account wins, a linked player takes it whole
            $vests = ['evo5-team' => 1, 'evo5-solo' => 1, 'evo6-team' => 2, 'evo6-solo' => 3];
            $vest = $vests[$name] ?? null;
            if ($vest !== null) {
                $stub->users([$world->code($name) => [$vest => LigaPayloadWorld::ligaAccount('1-LIGA1')]]);
            }

            PageGolden::page('liga-payload/' . $name, function () use ($world, $name, $stub): array {
                if (PageGolden::unified()) {
                    LigaPayloadWorld::migrate();
                    $sender = App::getServiceByType(StoredGameSender::class);
                    self::assertNotNull($sender);
                    self::assertTrue($sender->send([$world->code($name)]));
                } else {
                    LigaPayloadWorld::forget();
                    $game = $world->game($name);
                    self::assertTrue($stub->api->syncGames($game::SYSTEM, [$game]));
                }

                return $world->anonymise(['requests' => array_map(self::request(...), $stub->requests())]);
            });
        } finally {
            $db->rollback();
            LigaPayloadWorld::forget();
            $stub->stop();
        }
    }

    /**
     * A request with what differs from run to run by name: the ids the database gave and the time the file was copied.
     * The ids are the same numbers in both ways of sending; {@see LegacyGameDataTest} compares the bytes.
     *
     * @param array{0:string,1:string,2:string} $request
     *
     * @return array{request:string,body:mixed}
     */
    private static function request(array $request): array {
        [$method, $path, $body] = $request;
        $body = $body === '' ? null : json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        if (str_contains($path, 'tournament')) {
            // The standings come from the tournament's own tables, which do not move
            return ['request' => $method . ' ' . preg_replace('~/\d+$~', '/<tournament>', $path), 'body' => null];
        }
        foreach ($body['games'] ?? [] as $key => $game) {
            $game['id'] = '<game>';
            $game['fileTime'] = '<file time>';
            foreach (['group' => '<group>', 'music' => '<music>', 'table' => '<table>'] as $relation => $label) {
                if (isset($game[$relation]['id'])) {
                    $game[$relation]['id'] = $label;
                }
            }
            $game['tournamentGame'] = $game['tournamentGame'] === null ? null : '<match>';
            $game['tournament'] = $game['tournament'] === null ? null : '<tournament>';
            foreach ($game['teams'] as $teamKey => $team) {
                $game['teams'][$teamKey]['id'] = '<team ' . $team['color'] . '>';
            }
            $game['players'] = array_map(self::player(...), $game['players']);
            $body['games'][$key] = $game;
        }

        return ['request' => $method . ' ' . $path, 'body' => $body];
    }

    /**
     * @param array<string,mixed> $player
     *
     * @return array<string,mixed>
     */
    private static function player(array $player): array {
        $player['id'] = '<player ' . $player['vest'] . '>';
        if (isset($player['team'])) {
            $player['team']['id'] = '<team ' . $player['team']['color'] . '>';
        }
        if (isset($player['user'])) {
            $player['user'] = '<user ' . $player['code'] . '>';
        }
        foreach ($player['hitPlayers'] as $vest => $hit) {
            $player['hitPlayers'][$vest]['shot'] = '<player ' . $hit['shotVest'] . '>';
            $player['hitPlayers'][$vest]['target'] = '<player ' . $hit['targetVest'] . '>';
        }
        if (isset($player['players'])) {
            $player['players'] = array_map(self::player(...), $player['players']);
        }

        return $player;
    }
}
