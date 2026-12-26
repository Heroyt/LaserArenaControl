<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Competition\Models\Game;
use App\Competition\Models\Tournament;
use App\Competition\Services\TournamentProvider;
use App\Services\LaserLiga\LigaApi;
use App\Services\LaserLiga\PlayerProvider;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Response;
use Lsr\Core\App;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Golden\GoldenFixtures;

/**
 * `TournamentProvider::syncUpcomingGames()` pushes the games of every upcoming tournament to LaserLiga: one failing
 * tournament is reported, never the end of the others' synchronization.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`.
 * The tournaments this test creates are removed again.
 */
final class SyncUpcomingGamesTest extends TestCase
{
    private const int FIRST_PUBLIC_ID = 9001;
    private const int SECOND_PUBLIC_ID = 9002;

    /** @var list<int> */
    private array $tournamentIds = [];
    /** @var list<string> */
    private array $posted = [];

    protected function setUp(): void {
        // A tournament without a public ID cannot be synchronized and comes first; in the second test the next one throws.
        $this->createTournamentWithGame(null);
        $this->createTournamentWithGame(self::FIRST_PUBLIC_ID);
        $this->createTournamentWithGame(self::SECOND_PUBLIC_ID);
        ModelRepository::clearInstances();
    }

    protected function tearDown(): void {
        foreach ($this->tournamentIds as $id) {
            DB::delete(Tournament::TABLE, ['id_tournament = %i', $id]);
        }
    }

    #[Test]
    public function a_tournament_that_cannot_be_synchronized_does_not_stop_the_others(): void {
        $provider = $this->provider(static fn (string $path): Response => new Response(200, [], '{"groups":[],"games":[],"progressions":[]}'));

        self::assertFalse($provider->syncUpcomingGames(), 'The failure must be reported.');
        self::assertContains('/api/tournament/' . self::FIRST_PUBLIC_ID, $this->posted);
        self::assertContains('/api/tournament/' . self::SECOND_PUBLIC_ID, $this->posted);
    }

    #[Test]
    public function a_tournament_that_throws_does_not_stop_the_others(): void {
        $provider = $this->provider(static function (string $path): Response {
            if ($path === '/api/tournament/' . self::FIRST_PUBLIC_ID) {
                throw new RuntimeException('LaserLiga is down for this one');
            }
            return new Response(200, [], '{"groups":[],"games":[],"progressions":[]}');
        });

        self::assertFalse($provider->syncUpcomingGames());
        self::assertContains('/api/tournament/' . self::SECOND_PUBLIC_ID, $this->posted);
    }

    #[Test]
    public function the_public_ids_of_an_accepted_synchronisation_are_stored(): void {
        $tournament = Tournament::get($this->tournamentIds[1] ?? 0);
        $match = (int) DB::select(Game::TABLE, '[id_game]')->where('[id_tournament] = %i', $tournament->id)->fetchSingle(false);
        $provider = $this->provider(static fn (): Response => new Response(200, [], '{"groups":[],"games":{"' . $match . '":7001},"progressions":[]}'));

        self::assertTrue($provider->syncGames($tournament));
        self::assertSame(7001, (int) DB::select(Game::TABLE, '[id_public]')->where('[id_game] = %i', $match)->fetchSingle(false));
    }

    /** @param callable(string):Response $respond */
    private function provider(callable $respond): TournamentProvider {
        $api = $this->createStub(LigaApi::class);
        $api->method('post')->willReturnCallback(function (string $path) use ($respond): Response {
            $this->posted[] = $path;
            return $respond($path);
        });

        return new TournamentProvider(
            $api,
            $this->createStub(PlayerProvider::class),
            App::getService('cache'),
            GoldenFixtures::serializer(),
        );
    }

    private function createTournamentWithGame(?int $publicId): void {
        DB::insert(Tournament::TABLE, [
            'id_public' => $publicId,
            'name' => 'Sync test ' . ($publicId ?? 'unpublished'),
            'start' => new DateTimeImmutable('+1 day'),
        ]);
        $id = DB::getInsertId();
        $this->tournamentIds[] = $id;
        DB::insert(Game::TABLE, ['id_tournament' => $id, 'start' => new DateTimeImmutable('+1 day')]);
    }
}
