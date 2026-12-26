<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\CQRS\CommandHandlers\SyncGameCommandHandler;
use App\Game\Application\Query\GameReader;
use App\Game\Application\UnifiedGamesSwitch;
use App\Services\LaserLiga\Outbox\LaserLigaOutbox;
use App\Services\LaserLiga\Outbox\OutboxDelivery;
use App\Services\LaserLiga\Outbox\OutboxRepository;
use App\Services\LaserLiga\StoredGameSender;
use App\Services\SyncService;
use DateTimeInterface;
use Lsr\Core\Config;
use Lsr\Db\DB;
use Lsr\LgDomain\Game\Game;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Spiral\RoadRunner\Metrics\Metrics;
use Tests\Support\LigaPayloadWorld;
use Tests\Support\LigaStub;
use Tests\Support\Pages\UsesPageWorld;

use function assert;

/**
 * Sending, marking as sent, retries and sending again with the unified game tables on, against a LaserLiga of the test's
 * own. Every test migrates the games in a transaction it rolls back.
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:db`.
 */
final class LigaStoredGamesTest extends TestCase
{
    use UsesPageWorld;

    /** Services that keep the switch they were built with */
    private const array HOLD_THE_SWITCH = [LaserLigaOutbox::class, OutboxDelivery::class, StoredGameSender::class, SyncGameCommandHandler::class];

    private LigaStub $stub;
    private UnifiedGamesSwitch $previousSwitch;
    /** @var array<array-key, mixed> */
    private array $previousConfig = [];

    /** @return array<string, string> */
    private static function games(): array {
        return [
            'evo5' => 'evo5-0504011-0031_archive-1-team-deathmachbm',
            'evo6' => 'evo6-0602022-fs-0589-01-t-dm-13-bm',
        ];
    }

    protected function setUp(): void {
        parent::setUp();
        $world = $this->world();
        $this->previousSwitch = $this->switchTo(new UnifiedGamesSwitch(true));
        $this->stub = LigaStub::start($this->createStub(Metrics::class));
        $this->previousConfig = (new ReflectionProperty(Config::class, 'config'))->getValue(App::getServiceByType(Config::class));
        DB::getConnection()->begin();
        DB::delete(OutboxRepository::TABLE, ['1 = 1']);
        // Nothing was sent yet; the newer game is EVO-6
        DB::query('UPDATE [evo5_games] SET [sync] = 0, [start] = %s, [end] = %s WHERE [code] = %s', '2026-05-01 10:00:00', '2026-05-01 10:15:00', $world->code('evo5'));
        DB::query('UPDATE [evo6_games] SET [sync] = 0, [start] = %s, [end] = %s WHERE [code] = %s', '2026-06-01 10:00:00', '2026-06-01 10:15:00', $world->code('evo6'));
        LigaPayloadWorld::migrate();
    }

    protected function tearDown(): void {
        DB::getConnection()->rollback();
        LigaPayloadWorld::forget();
        (new ReflectionProperty(Config::class, 'config'))->setValue(App::getServiceByType(Config::class), $this->previousConfig);
        $this->stub->stop();
        $this->switchTo($this->previousSwitch);
        parent::tearDown();
    }

    #[Test]
    public function the_synchronisation_sends_the_games_not_sent_yet_newest_first_and_marks_them(): void {
        self::assertSame(2, SyncService::syncGames(5));

        self::assertSame(
            ['evo6', 'evo5'],
            $this->sent(),
        );
        self::assertNotNull($this->syncedAt('evo5'));
        self::assertNotNull($this->syncedAt('evo6'));
        self::assertSame(0, SyncService::syncGames(5));
        self::assertSame([], $this->stub->requests());
    }

    #[Test]
    public function a_game_liga_refuses_stays_unsent(): void {
        $this->stub->status(500);

        self::assertSame(0, SyncService::syncGames(1));

        self::assertSame(['evo6'], $this->sent());
        self::assertNull($this->syncedAt('evo6'));
    }

    #[Test]
    public function the_account_liga_names_for_a_vest_is_stored_and_sent(): void {
        $this->stub->users([$this->world()->code('evo6') => [2 => LigaPayloadWorld::ligaAccount('1-LIGA2')]]);

        self::assertTrue($this->sender()->send([$this->world()->code('evo6')]));

        $user = DB::select('players', '[id_user]')->where('[code] = %s', '1-LIGA2')->fetchSingle(false);
        self::assertNotNull($user);
        $player = $this->stored('evo6')->player(2);
        self::assertSame($user, $player?->userId);
        $body = $this->bodies()[0];
        self::assertSame('1-LIGA2', $body['games'][0]['players'][2]['code']);
    }

    #[Test]
    public function the_outbox_keeps_a_refused_game_and_marks_it_once_liga_took_it(): void {
        $this->switchOutboxOn();
        $code = $this->world()->code('evo5');
        $outbox = App::getServiceByType(LaserLigaOutbox::class);
        self::assertNotNull($outbox);
        // Queued as a writer of the unified tables does: due at once, not held back as an unwrapped legacy save
        DB::getConnection()->transaction(static fn (): bool => $outbox->enqueueGame($code) === null);
        $delivery = App::getServiceByType(OutboxDelivery::class);
        self::assertNotNull($delivery);
        $this->stub->status(500);

        self::assertSame(0, $delivery->deliver());

        self::assertNull($this->syncedAt('evo5'));
        self::assertSame([1], $this->attempts());

        $this->stub->status(200);
        DB::update(OutboxRepository::TABLE, ['next_attempt_at' => '2026-01-01 00:00:00'], ['1 = 1']);
        $this->stub->requests();
        self::assertSame(1, $delivery->deliver());

        self::assertNotNull($this->syncedAt('evo5'));
        self::assertSame([], $this->attempts());
        self::assertSame(['evo5'], $this->sent());
    }

    #[Test]
    public function a_game_waiting_in_the_outbox_since_before_the_migration_is_sent(): void {
        $this->switchOutboxOn();
        $code = $this->world()->code('evo5');
        // Before the migration again: the row is queued while the game is in the legacy tables only
        DB::getConnection()->rollback();
        DB::getConnection()->begin();
        LigaPayloadWorld::forget();
        DB::delete(OutboxRepository::TABLE, ['1 = 1']);
        $outbox = App::getServiceByType(LaserLigaOutbox::class);
        self::assertNotNull($outbox);
        DB::getConnection()->transaction(static fn (): bool => $outbox->enqueueGame($code) === null);
        DB::update(OutboxRepository::TABLE, ['next_attempt_at' => '2026-01-01 00:00:00'], ['1 = 1']);
        LigaPayloadWorld::migrate();
        $delivery = App::getServiceByType(OutboxDelivery::class);
        self::assertNotNull($delivery);

        self::assertSame(1, $delivery->deliver());

        self::assertSame(['evo5'], $this->sent());
        self::assertNotNull($this->syncedAt('evo5'));
        self::assertSame([], $this->attempts());
    }

    #[Test]
    public function a_game_sent_again_counts_as_unsent_until_liga_took_it(): void {
        self::assertSame(2, SyncService::syncGames(5));
        $this->stub->requests();
        $this->stub->status(500);

        self::assertFalse($this->sender()->resend($this->world()->code('evo5')));

        self::assertNull($this->syncedAt('evo5'));
        self::assertSame(['evo5'], $this->sent());

        $this->switchOutboxOn();
        self::assertTrue($this->sender()->resend($this->world()->code('evo5')));
        self::assertSame([0], $this->attempts());
        self::assertSame([], $this->stub->requests());
        self::assertFalse($this->sender()->resend('g-unknown'));
    }

    #[Test]
    public function the_send_after_an_import_lists_every_vest_of_players_who_share_a_name(): void {
        $stored = $this->stored('evo5');
        $team = $stored->player(1)?->team;
        DB::update('game_players', ['name' => 'Twin', 'team_id' => $team?->id], ['[game_id] = %i AND [vest] IN (1, 2)', $stored->id]);

        self::assertTrue($this->sender()->send([$this->world()->code('evo5')], linkPlayers: false));
        self::assertTrue($this->sender()->send([$this->world()->code('evo5')]));

        [$imported, $later] = $this->bodies();
        self::assertSame(count($stored->players()), count($imported['games'][0]['players']));
        self::assertSame(count($stored->players()) - 1, count($later['games'][0]['players']));
        self::assertArrayNotHasKey('name', $later['games'][0]['players'][1]);
    }

    private function sender(): StoredGameSender {
        $sender = App::getServiceByType(StoredGameSender::class);
        self::assertNotNull($sender);

        return $sender;
    }

    private function stored(string $name): Game {
        $stored = App::getServiceByType(GameReader::class)?->byCode($this->world()->code($name));
        self::assertNotNull($stored);

        return $stored->game;
    }

    private function syncedAt(string $name): ?DateTimeInterface {
        return $this->stored($name)->syncedAt;
    }

    /** @return list<array<string,mixed>> The `games` requests since the last call */
    private function bodies(): array {
        $bodies = [];
        foreach ($this->stub->requests() as [$method, $path, $body]) {
            if ($method === 'POST' && $path === '/api/games') {
                $bodies[] = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $bodies;
    }

    /** @return list<string> Names of the games sent since the last call, in order */
    private function sent(): array {
        $names = [];
        foreach ($this->bodies() as $body) {
            foreach ($body['games'] as $game) {
                $names[] = $game['code'] === $this->world()->code('evo5') ? 'evo5' : 'evo6';
            }
        }

        return $names;
    }

    /** @return list<int> Failed attempts of each waiting row */
    private function attempts(): array {
        return array_map(
            static fn ($row): int => (int) $row->attempts,
            array_values(DB::select(OutboxRepository::TABLE, '[attempts]')->fetchAll(cache: false)),
        );
    }

    private function switchOutboxOn(): void {
        $config = App::getServiceByType(Config::class);
        $property = new ReflectionProperty(Config::class, 'config');
        $values = $property->getValue($config);
        $values['ENV']['LIGA_OUTBOX'] = 'true';
        $property->setValue($config, $values);
    }

    private function switchTo(UnifiedGamesSwitch $switch): UnifiedGamesSwitch {
        $container = App::getContainer();
        $previous = $container->getService('game.unifiedSwitch');
        assert($previous instanceof UnifiedGamesSwitch);
        $container->removeService('game.unifiedSwitch');
        $container->addService('game.unifiedSwitch', $switch);
        foreach (self::HOLD_THE_SWITCH as $class) {
            foreach ($container->findByType($class) as $name) {
                $container->removeService($name);
            }
        }

        return $previous;
    }
}
