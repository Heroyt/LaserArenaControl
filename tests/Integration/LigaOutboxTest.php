<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Competition\Models\Tournament;
use App\Competition\Services\TournamentProvider;
use App\Core\App;
use App\Core\Extensions\GameDataExtensionInterface;
use App\Game\Application\Query\GameReader;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Infrastructure\DibiLigaState;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\Game;
use App\GameModels\Game\Player;
use App\GameModels\Game\Team;
use App\Models\MusicMode;
use App\Services\FeatureConfig;
use App\Services\GameSaver;
use App\Services\LaserLiga\LigaApi;
use App\Services\LaserLiga\Outbox\LaserLigaOutbox;
use App\Services\LaserLiga\Outbox\OutboxDelivery;
use App\Services\LaserLiga\Outbox\OutboxGameExtension;
use App\Services\LaserLiga\Outbox\OutboxKind;
use App\Services\LaserLiga\Outbox\OutboxRepository;
use App\Services\LaserLiga\PlayerProvider;
use App\Services\LaserLiga\StoredGameSender;
use App\Services\ResultFileImporter;
use App\Tools\ResultParsing\Evo5\ResultsParser;
use Closure;
use DateTimeImmutable;
use Dibi\Row;
use GuzzleHttp\Psr7\Response;
use Lsr\Caching\Cache;
use Lsr\Core\Config;
use Lsr\Db\Connection;
use Lsr\Db\DB;
use Lsr\Logging\Logger;
use Lsr\Serializer\Mapper;
use Nette\Caching\Storages\MemoryStorage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Lock\LockFactory;
use Tests\Support\Golden\GoldenFixtures;
use Tests\Support\RecordingLogger;

/**
 * The LaserLiga outbox (LAC-16): a game is queued in the transaction that saves it whole, delivered with backoff and
 * marked synchronised, and a change made during a delivery is sent again. A delivery runs beside a save on its own
 * database connection, as the scheduler's does.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`. The outbox
 * table is emptied and the games this test creates are removed again.
 */
final class LigaOutboxTest extends TestCase
{
    private const string PLAYED = __DIR__ . '/../Golden/games/evo5-0504006-0615_archive-2-solo-dubstep.game';
    /** A team game: its own save() commits the game and its teams before the players. */
    private const string TEAM_GAME = __DIR__ . '/../Golden/games/evo5-0504006-0619_archive-3-team-apokalypsa.game';

    private int $lastGameId;
    private Config $config;
    /** @var array<string, mixed> */
    private array $originalConfig = [];
    private DateTimeImmutable $now;
    /** @var array<class-string, list<GameDataExtensionInterface>> Extensions the test changed: class => originals */
    private array $extensions = [];

    protected function setUp(): void {
        DB::delete(OutboxRepository::TABLE, ['1 = 1']);
        $this->lastGameId = (int) DB::select('evo5_games', 'MAX([id_game])')->fetchSingle(false);
        // Ahead of the application clock on any day: what it writes is due for the clock of the test.
        $this->now = new DateTimeImmutable('tomorrow 12:00');
        $config = App::getServiceByType(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $this->config = $config;
        $this->originalConfig = (new ReflectionProperty(Config::class, 'config'))->getValue($config);
        $this->switchOutbox(true);
    }

    protected function tearDown(): void {
        foreach ($this->extensions as $class => $extensions) {
            (new ReflectionProperty($class, 'extensions'))->setValue(null, $extensions);
        }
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
            self::assertFalse(GameSaver::save($game));
        } finally {
            $property->setValue(null, $extensions);
        }
        self::assertSame(0, $this->pending());
        self::assertSame($this->lastGameId, (int) DB::select('evo5_games', 'MAX([id_game])')->fetchSingle(false));

        $game = $this->parse();
        self::assertTrue(GameSaver::save($game));

        self::assertSame(1, $this->pending());
        self::assertSame($game->code, DB::select(OutboxRepository::TABLE, '[entity]')->fetchSingle(false));
    }

    #[Test]
    public function nothing_is_queued_while_the_outbox_is_off(): void {
        $this->switchOutbox(false);

        self::assertTrue(GameSaver::save($this->parse()));

        self::assertSame(0, $this->pending());
    }

    #[Test]
    public function a_failed_delivery_waits_longer_each_time_and_a_delivered_game_is_marked_synchronised(): void {
        $game = $this->parse();
        self::assertTrue(GameSaver::save($game));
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
        self::assertTrue(GameSaver::save($game));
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
    public function a_delivery_during_an_import_sends_no_incomplete_game(): void {
        $game = $this->parse(self::TEAM_GAME);
        $players = count($game->players);
        $sent = [];
        $delivery = $this->delivery(function (string $system, array $games) use (&$sent): bool {
            $sent[] = count($games[0]->players);
            return true;
        });
        // The game's row and teams are written, the other players are not yet.
        $this->whenTheFirstPlayerIsSaved($game, fn () => $this->onAnotherConnection($delivery->deliver(...)));

        $this->import($game);

        self::assertSame([], $sent);
        self::assertSame(1, $this->pending());
        self::assertSame(1, $delivery->deliver());
        self::assertSame([$players], $sent);
        self::assertSame(1, $this->sync($game->code));
    }

    #[Test]
    public function a_save_that_dies_between_the_game_and_its_players_leaves_neither_game_nor_row(): void {
        $game = $this->parse(self::TEAM_GAME);
        $this->whenTheFirstPlayerIsSaved($game, static function (): void {
            throw new RuntimeException('The process dies.');
        });

        try {
            $this->import($game);
            self::fail('The save did not fail.');
        } catch (RuntimeException $e) {
            self::assertSame('The process dies.', $e->getMessage());
        }

        self::assertSame(0, $this->pending());
        self::assertSame($this->lastGameId, (int) DB::select('evo5_games', 'MAX([id_game])')->fetchSingle(false));
    }

    #[Test]
    public function a_game_saved_again_during_its_delivery_is_sent_again_as_it_is_then(): void {
        $game = $this->parse(self::TEAM_GAME);
        $this->import($game);
        $names = [];
        $delivery = $this->delivery(function (string $system, array $games) use (&$names, $game): bool {
            $names[] = $games[0]->players->first()?->name;
            if (count($names) === 1) {
                $again = GameFactory::getByCode($game->code);
                self::assertNotNull($again);
                $player = $again->players->first();
                self::assertNotNull($player);
                $player->name = 'Renamed';
                $again->sync = false;
                self::assertTrue(GameSaver::save($again));
            }
            return true;
        });

        $delivery->deliver();
        self::assertSame(1, $this->pending());
        self::assertSame(0, $this->sync($game->code));

        $delivery->deliver();
        self::assertSame('Renamed', $names[1] ?? null);
        self::assertSame(0, $this->pending());
        self::assertSame(1, $this->sync($game->code));
    }

    /** A caller that forgets GameSaver: the game is not lost and does not go out incomplete. */
    #[Test]
    public function a_game_saved_without_the_saver_is_held_back_and_reported(): void {
        $this->now = new DateTimeImmutable();
        $game = $this->parse(self::TEAM_GAME);
        $players = count($game->players);
        $logger = new RecordingLogger();
        $this->replaceOutboxExtension($game, $logger);
        $sent = [];
        $delivery = $this->delivery(function (string $system, array $games) use (&$sent): bool {
            $sent[] = count($games[0]->players);
            return true;
        });
        $this->whenTheFirstPlayerIsSaved($game, fn () => $this->onAnotherConnection($delivery->deliver(...)));

        self::assertTrue($game->save());
        $delivery->deliver();

        self::assertSame([], $sent);
        self::assertSame(1, $this->pending());
        self::assertSame('error', $logger->records[0]['level'] ?? null);
        self::assertStringContainsString(basename(__FILE__), (string) ($logger->records[0]['context']['caller'] ?? ''));

        $this->now = $this->now->modify('+2 minutes');
        self::assertSame(1, $delivery->deliver());
        self::assertSame([$players], $sent);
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

    private function import(Game $game): void {
        $cache = App::getService('cache');
        self::assertInstanceOf(Cache::class, $cache);
        (new ResultFileImporter($cache))->importParsed(
            $game,
            'evo5',
            self::TEAM_GAME,
            time(),
            3600,
            3600,
            new Logger(LOG_DIR, 'outbox-test'),
        );
    }

    private function sync(string $code): int {
        return (int) DB::select('evo5_games', '[sync]')->where('[code] = %s', $code)->fetchSingle(false);
    }

    /** Runs once, inside the first player's save. */
    private function whenTheFirstPlayerIsSaved(Game $game, Closure $do): void {
        $player = $game->players->first();
        self::assertNotNull($player);
        $this->setExtensions($player::class, [...$player::getExtensions(), new class ($do) implements GameDataExtensionInterface {
            public function __construct(private ?Closure $do) {
            }

            public function init(Game|Team|Player $game): void {
            }

            public function parseRow(Row $row, Game|Team|Player $game): void {
            }

            public function addQueryData(array &$data, Game|Team|Player $game): void {
            }

            public function addJsonData(array &$data, Game|Team|Player $game): void {
            }

            public function save(Game|Team|Player $game): bool {
                $do = $this->do;
                $this->do = null;
                $do?->__invoke();
                return true;
            }
        }]);
    }

    private function replaceOutboxExtension(Game $game, RecordingLogger $logger): void {
        $config = App::getServiceByType(Config::class);
        $features = App::getServiceByType(FeatureConfig::class);
        $clock = App::getServiceByType(ClockInterface::class);
        self::assertInstanceOf(Config::class, $config);
        self::assertInstanceOf(FeatureConfig::class, $features);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $outbox = new LaserLigaOutbox($config, $features, new OutboxRepository(), $clock, $logger, new UnifiedGamesSwitch(false));
        $this->setExtensions($game::class, array_map(
            static fn (GameDataExtensionInterface $extension) => $extension instanceof OutboxGameExtension
                ? new OutboxGameExtension($outbox)
                : $extension,
            $game::getExtensions(),
        ));
    }

    /**
     * @param class-string                      $class
     * @param list<GameDataExtensionInterface> $extensions
     */
    private function setExtensions(string $class, array $extensions): void {
        $property = new ReflectionProperty($class, 'extensions');
        $this->extensions[$class] ??= $class::getExtensions();
        $property->setValue(null, $extensions);
    }

    /** As a process of its own: it sees only what is committed. */
    private function onAnotherConnection(Closure $do): void {
        $connection = DB::getConnection();
        $mapper = App::getServiceByType(Mapper::class);
        self::assertInstanceOf(Mapper::class, $mapper);
        DB::init(new Connection(new Cache(new MemoryStorage()), $mapper, App::getContainer()->getParameters()['db']));
        try {
            $do();
        } finally {
            DB::init($connection);
        }
    }

    private function parse(string $file = self::PLAYED): Game {
        $parser = App::getService('result.parser.evo5');
        self::assertInstanceOf(ResultsParser::class, $parser);
        $parser->setFile($file);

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

        $sender = App::getServiceByType(StoredGameSender::class);
        $reader = App::getServiceByType(GameReader::class);
        $state = App::getServiceByType(DibiLigaState::class);
        self::assertNotNull($sender);
        self::assertNotNull($reader);
        self::assertNotNull($state);

        return new OutboxDelivery($this->outbox(), new OutboxRepository(), $api, $locks, $clock, new NullLogger(), new UnifiedGamesSwitch(false), $sender, $reader, $state);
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
