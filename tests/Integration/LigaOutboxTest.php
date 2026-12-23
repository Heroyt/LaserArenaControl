<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Competition\Models\Tournament;
use App\Competition\Services\TournamentProvider;
use App\Core\App;
use App\Core\Extensions\GameDataExtensionInterface;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\Game;
use App\GameModels\Game\Player;
use App\GameModels\Game\Team;
use App\Models\MusicMode;
use App\Services\LaserLiga\LigaApi;
use App\Services\LaserLiga\Outbox\LaserLigaOutbox;
use App\Services\LaserLiga\Outbox\OutboxDelivery;
use App\Services\LaserLiga\Outbox\OutboxKind;
use App\Services\LaserLiga\Outbox\OutboxRepository;
use App\Services\LaserLiga\PlayerProvider;
use App\Tools\ResultParsing\Evo5\ResultsParser;
use DateTimeImmutable;
use Dibi\Row;
use GuzzleHttp\Psr7\Response;
use Lsr\Core\Config;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Lock\LockFactory;
use Tests\Support\Golden\GoldenFixtures;

/**
 * The LaserLiga outbox (LAC-16): a game is queued in the transaction that saves it, delivered with backoff and marked
 * synchronised, and a change made during a delivery is sent again.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`. The outbox
 * table is emptied and the games this test creates are removed again.
 */
final class LigaOutboxTest extends TestCase
{
    private const string PLAYED = __DIR__ . '/../Golden/games/evo5-0504006-0615_archive-2-solo-dubstep.game';

    private int $lastGameId;
    private Config $config;
    /** @var array<string, mixed> */
    private array $originalConfig = [];
    private DateTimeImmutable $now;

    protected function setUp(): void {
        DB::delete(OutboxRepository::TABLE, ['1 = 1']);
        $this->lastGameId = (int) DB::select('evo5_games', 'MAX([id_game])')->fetchSingle(false);
        $this->now = new DateTimeImmutable('2026-12-23 12:00:00');
        $config = App::getServiceByType(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $this->config = $config;
        $this->originalConfig = (new ReflectionProperty(Config::class, 'config'))->getValue($config);
        $this->switchOutbox(true);
    }

    protected function tearDown(): void {
        $this->switchOutbox(false);
        foreach (DB::select('evo5_games', '[code]')->where('[id_game] > %i', $this->lastGameId)->fetchAll(cache: false) as $row) {
            GameFactory::getByCode($row->code)?->delete();
        }
        DB::delete(OutboxRepository::TABLE, ['1 = 1']);
        (new ReflectionProperty(Config::class, 'config'))->setValue($this->config, $this->originalConfig);
    }

    #[Test]
    public function a_game_and_its_outbox_row_are_written_together(): void {
        $game = $this->parse();
        $property = new ReflectionProperty($game::class, 'extensions');
        $extensions = $game::getExtensions();
        // Fails after every other extension, the outbox one included, has saved.
        $property->setValue(null, [...$extensions, $this->failingExtension()]);
        try {
            self::assertFalse($game->save());
        } finally {
            $property->setValue(null, $extensions);
        }
        self::assertSame(0, $this->pending());
        self::assertSame($this->lastGameId, (int) DB::select('evo5_games', 'MAX([id_game])')->fetchSingle(false));

        $game = $this->parse();
        self::assertTrue($game->save());

        self::assertSame(1, $this->pending());
        self::assertSame($game->code, DB::select(OutboxRepository::TABLE, '[entity]')->fetchSingle(false));
    }

    #[Test]
    public function nothing_is_queued_while_the_outbox_is_off(): void {
        $this->switchOutbox(false);

        self::assertTrue($this->parse()->save());

        self::assertSame(0, $this->pending());
    }

    #[Test]
    public function a_failed_delivery_waits_longer_each_time_and_a_delivered_game_is_marked_synchronised(): void {
        $game = $this->parse();
        self::assertTrue($game->save());
        // The row was written by the application clock; make it due for the clock of this test.
        DB::update(OutboxRepository::TABLE, ['next_attempt_at' => $this->now], ['1 = 1']);

        $accept = false;
        $sent = [];
        $delivery = $this->delivery(function (string $system, array $games) use (&$accept, &$sent): bool {
            $sent[] = $games[0]->code;
            return $accept;
        });

        self::assertSame(0, $delivery->deliver());
        // Not due again before the backoff passed.
        $this->now = $this->now->modify('+9 seconds');
        self::assertSame(0, $delivery->deliver());
        self::assertCount(1, $sent);

        $this->now = $this->now->modify('+1 second');
        self::assertSame(0, $delivery->deliver());
        self::assertCount(2, $sent);
        // The second failure doubles the wait.
        $this->now = $this->now->modify('+19 seconds');
        self::assertSame(0, $delivery->deliver());
        self::assertCount(2, $sent);
        $status = $this->outbox()->status();
        self::assertSame([1, 1], [$status->pending, $status->failing]);

        $this->now = $this->now->modify('+1 second');
        $accept = true;
        self::assertSame(1, $delivery->deliver());

        self::assertSame(0, $this->pending());
        self::assertSame([$game->code, $game->code, $game->code], $sent);
        self::assertSame(1, (int) DB::select('evo5_games', '[sync]')->where('[code] = %s', $game->code)->fetchSingle(false));
    }

    #[Test]
    public function a_change_made_during_a_delivery_is_sent_again(): void {
        $game = $this->parse();
        self::assertTrue($game->save());
        DB::update(OutboxRepository::TABLE, ['next_attempt_at' => $this->now], ['1 = 1']);

        $delivery = $this->delivery(function () use ($game): bool {
            (new OutboxRepository())->enqueue(OutboxKind::GAME, $game->code, $this->now);
            return true;
        });
        $delivery->deliver();

        self::assertSame(1, $this->pending());
        self::assertSame(0, (int) DB::select('evo5_games', '[sync]')->where('[code] = %s', $game->code)->fetchSingle(false));
    }

    #[Test]
    public function a_changed_music_mode_is_queued_once(): void {
        $music = new MusicMode();
        $music->name = 'outbox test';
        $music->fileName = 'upload/outbox-test.mp3';
        try {
            self::assertTrue($music->save());
            $music->order = 2;
            self::assertTrue($music->save());

            self::assertSame(1, $this->pending());
            self::assertSame('music', DB::select(OutboxRepository::TABLE, '[kind]')->fetchSingle(false));
        } finally {
            $music->delete();
        }
    }

    /** LaserLiga creates what arrives without a public ID, so a tournament must not be retried blindly. */
    #[Test]
    public function a_tournament_is_sent_at_once_and_never_queued(): void {
        $tournament = new Tournament();
        $tournament->name = 'Outbox test';
        $tournament->start = new DateTimeImmutable('+1 day');
        $tournament->idPublic = 9003;
        self::assertTrue($tournament->save());

        $posted = [];
        $api = $this->createStub(LigaApi::class);
        $api->method('post')->willReturnCallback(function (string $path) use (&$posted): Response {
            $posted[] = $path;
            throw new RuntimeException('The answer is lost.');
        });
        $provider = new TournamentProvider(
            $api,
            $this->createStub(PlayerProvider::class),
            App::getService('cache'),
            GoldenFixtures::serializer(),
        );

        try {
            try {
                self::assertFalse($provider->syncGames($tournament));
            } catch (RuntimeException) {
                // Reported either way; what matters is that nothing sends it again by itself.
            }
            self::assertSame(['/api/tournament/9003'], $posted);
            self::assertSame(0, $this->pending());
        } finally {
            DB::delete(Tournament::TABLE, ['id_tournament = %i', $tournament->id]);
        }
    }

    private function parse(): Game {
        $parser = App::getService('result.parser.evo5');
        self::assertInstanceOf(ResultsParser::class, $parser);
        $parser->setFile(self::PLAYED);

        return $parser->parse();
    }

    private function pending(): int {
        return $this->outbox()->status()->pending;
    }

    private function outbox(): LaserLigaOutbox {
        $outbox = App::getServiceByType(LaserLigaOutbox::class);
        self::assertInstanceOf(LaserLigaOutbox::class, $outbox);

        return $outbox;
    }

    private function switchOutbox(bool $on): void {
        $values = $this->originalConfig;
        $values['ENV']['LIGA_OUTBOX'] = $on ? 'true' : 'false';
        (new ReflectionProperty(Config::class, 'config'))->setValue($this->config, $values);
    }

    /**
     * @param callable(string, list<Game>): bool $syncGames What LaserLiga answers
     */
    private function delivery(callable $syncGames): OutboxDelivery {
        $api = $this->createStub(LigaApi::class);
        $api->method('syncGames')->willReturnCallback($syncGames);
        $locks = App::getServiceByType(LockFactory::class);
        self::assertInstanceOf(LockFactory::class, $locks);

        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturnCallback(fn (): DateTimeImmutable => $this->now);

        return new OutboxDelivery($this->outbox(), new OutboxRepository(), $api, $locks, $clock, new NullLogger());
    }

    private function failingExtension(): GameDataExtensionInterface {
        return new class implements GameDataExtensionInterface {
            public function init(Game|Team|Player $game): void {
            }

            public function parseRow(Row $row, Game|Team|Player $game): void {
            }

            public function addQueryData(array &$data, Game|Team|Player $game): void {
            }

            public function addJsonData(array &$data, Game|Team|Player $game): void {
            }

            public function save(Game|Team|Player $game): bool {
                return false;
            }
        };
    }
}
