<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Agent\Live\LiveEventIntake;
use App\Agent\Live\LiveSystemDirectory;
use App\Agent\Protocol\AgentMessageHandler;
use App\Agent\Results\AgentResultUploader;
use App\Agent\Results\CommandBusResultImportDispatcher;
use App\Agent\Timeline\GameTimelines;
use App\Agent\Timeline\LiveEventArchive;
use App\Core\Info;
use App\CQRS\CommandHandlers\ImportResultFileCommandHandler;
use App\CQRS\Commands\ImportResultFileCommand;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use App\Devices\IssuedToken;
use App\Game\Application\UnifiedGamesSwitch;
use App\GameModels\Factory\GameFactory;
use App\Http\Controllers\Api\AgentEndpoint;
use App\Models\System;
use App\Services\ResultFileImporter;
use App\Services\ResultFileImportFinalizer;
use App\Services\ResultFileImportStateRepository;
use App\Services\ResultFileRewriteCheck;
use App\Services\ResultFileVersionFactory;
use App\Services\ResultPrintService;
use App\Services\ResultsPrecacheService;
use DateTimeImmutable;
use DateTimeZone;
use Dibi\DriverException;
use Lsr\Core\App;
use Lsr\CQRS\CommandBus;
use Lsr\Db\DB;
use Lsr\LgDomain\Repository\TimelineRepository;
use Lsr\LgDomain\Timeline\GameEvent;
use Lsr\LgDomain\Timeline\HitCompleteness;
use Lsr\Orm\Exceptions\ModelNotFoundException;
use Lsr\Roadrunner\Tasks\TaskProducer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Redis;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Tests\Support\DisposableDatabase;
use Tests\Support\InProcessClient;
use Tests\Support\RecordingLogger;

/**
 * The events of a game from the agent's messages to `game_events`, through the real application: the live intake, the
 * upload of the result file and its import.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`. What the tests
 * create is removed again.
 */
final class GameTimelinesTest extends TestCase
{
    use DisposableDatabase;

    private const int SYSTEM_ID = 1;
    /** A finished solo game of vests 2 and 3 that started at 15:41:38 local time (winter, UTC+1) */
    private const string GAME = __DIR__ . '/../Golden/games/evo5-0504006-0615_archive-2-solo-dubstep.game';
    private const string FILE = '0615.game';
    private const string PATH = 'agent://' . self::SYSTEM_ID . '/' . self::FILE;
    private const string RUN = 'events-run';

    private IssuedToken $agent;
    private object $precache;
    private int $seq = 0;
    /** @var list<string> */
    private array $codes = [];

    protected function setUp(): void {
        try {
            System::get(self::SYSTEM_ID);
        } catch (ModelNotFoundException) {
            self::fail('System ' . self::SYSTEM_ID . ' is missing: run `php bin/console install` on the test database.');
        }
        $registry = App::getServiceByType(DeviceRegistry::class);
        self::assertInstanceOf(DeviceRegistry::class, $registry);
        $this->agent = $registry->register(DeviceType::AGENT, 'timeline test', self::SYSTEM_ID);
        Info::set('evo5-game-started', null);
        DB::delete(LiveEventArchive::TABLE, ['system_id = %i', self::SYSTEM_ID]);
        $this->clearLive();

        // There is no RoadRunner job queue in a test run: precache through the Redis list the cron mode uses.
        $container = App::getContainer();
        $redis = App::getServiceByType(Redis::class);
        $printService = App::getServiceByType(ResultPrintService::class);
        $taskProducer = App::getServiceByType(TaskProducer::class);
        self::assertInstanceOf(Redis::class, $redis);
        self::assertInstanceOf(ResultPrintService::class, $printService);
        self::assertInstanceOf(TaskProducer::class, $taskProducer);
        $this->precache = App::getService('resultPrecache');
        $container->removeService('resultPrecache');
        $container->addService('resultPrecache', new ResultsPrecacheService($redis, $printService, $taskProducer, 'cron'));

        $this->send(['type' => 'hello', 'v' => 0, 'system' => '1', 'run' => self::RUN]);
    }

    protected function tearDown(): void {
        // Before the games go: with the switch on they are in the unified tables
        foreach ($this->codes as $code) {
            DB::delete('games', ['code = %s', $code]);
        }
        $this->unified(false);
        $container = App::getContainer();
        $container->removeService('resultPrecache');
        $container->addService('resultPrecache', $this->precache);
        $timelines = App::getServiceByType(TimelineRepository::class);
        self::assertInstanceOf(TimelineRepository::class, $timelines);
        foreach ($this->codes as $code) {
            $timelines->remove($code);
            GameFactory::getByCode($code)?->delete();
        }
        DB::delete(LiveEventArchive::TABLE, ['system_id = %i', self::SYSTEM_ID]);
        DB::delete(ResultFileImportStateRepository::TABLE, ['path_hash = %s', sha1(self::PATH)]);
        DB::delete('devices', ['id_device = %i', $this->agent->device->id]);
        App::getServiceByType(Redis::class)?->del('lac:agent:' . $this->agent->device->id . ':connection');
        $this->clearLive();
        Info::set('evo5-game-started', null);
    }

    #[Test]
    #[DataProvider('tables')]
    public function the_events_of_a_game_are_its_timeline_however_often_it_is_imported(bool $unified): void {
        $this->unified($unified);
        $first = [
            $this->phase('playing', '15:41:39'),
            $this->pods('15:41:40'),
            // "No shots yet" before the pack's first hit says nothing; after it, the pack dropped out
            $this->event('noShots', ['vest' => 3], '15:41:45'),
            $this->hit('15:41:50', 2, 3),
            $this->hit('15:42:00', 3, 2),
            $this->power('15:42:05', 3, 'shield', true),
            // On a mine and by a mine
            $this->hit('15:42:10', 2, 59),
            $this->hit('15:42:11', 59, 3),
            // Names of players are not kept
            $this->event('ranking', ['ranking' => ['players' => [['vest' => 2, 'name' => 'Player 01']]]], '15:42:12'),
        ];
        self::assertSame(200, $this->send(...$first)->getStatusCode());

        // LAC restarts in mid-game and loses its live state; the agent sends the last events again, then goes on
        $this->clearLive();
        $this->send(['type' => 'hello', 'v' => 0, 'system' => '1', 'run' => self::RUN]);
        $second = [
            ...array_slice($first, -3),
            $this->hit('15:42:20', 2, 3),
            $this->event('noShots', ['vest' => 2], '15:42:25'),
            $this->power('15:42:30', 3, 'shield', false),
            $this->lives('15:42:40', ['vest' => 2, 'left' => 7]),
            $this->phase('over', '15:56:38'),
            $this->hit('15:56:45', 2, 3, late: true),
        ];
        self::assertSame(200, $this->send(...$second)->getStatusCode());

        self::assertSame(0, (int) DB::query("SELECT COUNT(*) FROM %n WHERE [event] = 'ranking'", LiveEventArchive::TABLE)->fetchSingle());
        self::assertNull($this->gameCode(), 'Nothing is imported yet');

        $code = $this->import((string) file_get_contents(self::GAME));
        $rows = self::stored($code);

        self::assertSame(
            ['phase' => 2, 'pod' => 1, 'hit' => 5, 'power' => 2, 'podHit' => 1, 'status' => 1, 'lives' => 1],
            array_count_values(array_column($rows, 'type')),
        );
        self::assertSame(range(1, 13), array_column($rows, 'seq'));
        // From the start of the result file, 15:41:38; the late hit counts, told after the end
        self::assertSame(['phase', 1000], [$rows[0]['type'], $rows[0]['t']]);
        self::assertSame(['hit', 2, 3, 907000, ['late' => true]], [$rows[12]['type'], $rows[12]['vest'], $rows[12]['target'], $rows[12]['t'], $rows[12]['data']]);
        self::assertEquals(new HitCompleteness(4, 4, 112), self::completeness($code));

        // A rewritten result file, then the same file imported again
        $this->import(file_get_contents(self::GAME) . "\n");
        self::assertSame($rows, self::stored($code));
        $this->importAgain((string) file_get_contents(self::GAME) . "\n");
        self::assertSame($rows, self::stored($code));

        // The agent's buffer arrives after the import
        $this->send($this->hit('15:56:46', 3, 2, late: true));
        self::assertCount(14, self::stored($code));
        self::assertEquals(new HitCompleteness(5, 5, 112), self::completeness($code));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function tables(): iterable {
        yield 'the legacy tables' => [false];
        yield 'the unified tables' => [true];
    }

    #[Test]
    #[DataProvider('tables')]
    public function events_that_all_arrive_after_the_import_give_the_same_timeline(bool $unified): void {
        $this->unified($unified);
        $batches = [
            [$this->phase('playing', '15:41:39'), $this->hit('15:41:50', 2, 3), $this->hit('15:42:00', 3, 2)],
            [$this->power('15:42:05', 3, 'shield', true), $this->hit('15:42:10', 2, 59)],
            [$this->phase('over', '15:56:38'), $this->hit('15:56:45', 2, 3, late: true)],
        ];
        // The agent has no connection during the whole game: the result comes first, then its buffer
        $code = $this->import((string) file_get_contents(self::GAME));
        self::assertSame([], self::stored($code));
        self::assertSame($unified ? 1 : 0, (int) DB::select('games', 'COUNT(*)')->where('code = %s', $code)->fetchSingle(false));
        foreach ($batches as $batch) {
            self::assertSame(200, $this->send(...$batch)->getStatusCode());
            // LAC restarts between the batches
            $this->clearLive();
            $this->send(['type' => 'hello', 'v' => 0, 'system' => '1', 'run' => self::RUN]);
        }
        // Another day's game with the same number does not join it
        $this->send($this->hit('15:57:00', 3, 2, gameStart: '2018-01-14T15:41:39', gameSeq: 2));
        $late = self::stored($code);
        self::assertCount(7, $late);
        $this->importAgain((string) file_get_contents(self::GAME));
        self::assertSame($late, self::stored($code));
        self::assertEquals(new HitCompleteness(3, 3, 112), self::completeness($code));

        // The same events in the usual order, before the import
        $timelines = App::getServiceByType(TimelineRepository::class);
        self::assertInstanceOf(TimelineRepository::class, $timelines);
        $timelines->remove($code);
        DB::query('UPDATE %n SET [game_code] = NULL', LiveEventArchive::TABLE);
        $this->importAgain((string) file_get_contents(self::GAME));

        self::assertSame(self::stored($code), $late);
        self::assertSame(range(1, 7), array_column($late, 'seq'));
    }

    #[Test]
    public function events_that_fit_no_game_are_kept_apart_and_removed_after_their_time(): void {
        // The same number of the game, played the day before
        $this->send($this->hit('15:41:50', 2, 3, gameStart: '2018-01-14T15:41:39'));

        $code = $this->import((string) file_get_contents(self::GAME));

        self::assertSame([], self::stored($code), 'A game without events is a normal game');
        self::assertNull(self::completeness($code));
        self::assertSame(1, $this->kept());

        $logger = new RecordingLogger();
        $this->timelines('+29 days', $logger)->cleanUp();
        self::assertSame(1, $this->kept());

        $this->timelines('+31 days', $logger)->cleanUp();
        self::assertSame(0, $this->kept());
        self::assertStringContainsString('1 live events of 1 games of the feed that fit no imported game', $logger->records[0]['message'] ?? '');
    }

    #[Test]
    public function the_timeline_stays_when_its_events_are_gone(): void {
        $this->send($this->hit('15:41:50', 2, 3));
        $code = $this->import((string) file_get_contents(self::GAME));
        $rows = self::stored($code);

        $logger = new RecordingLogger();
        $this->timelines('+31 days', $logger)->cleanUp();
        $this->importAgain((string) file_get_contents(self::GAME));

        self::assertSame(0, $this->kept());
        self::assertSame($rows, self::stored($code));
        self::assertSame([], $logger->records, 'Events of an imported game are not reported');
    }

    #[Test]
    public function a_batch_whose_events_cannot_be_kept_is_sent_again(): void {
        $this->requireDisposableDatabase();
        $hit = $this->hit('15:41:50', 2, 3);
        DB::query('RENAME TABLE %n TO %n', LiveEventArchive::TABLE, 'live_events_away');
        try {
            // The request fails, so the agent does not take the event as delivered
            $this->send($hit);
            self::fail('A batch was confirmed without its events being kept');
        } catch (DriverException) {
        } finally {
            DB::query('RENAME TABLE %n TO %n', 'live_events_away', LiveEventArchive::TABLE);
        }

        self::assertSame(200, $this->send($hit)->getStatusCode());
        self::assertSame(1, $this->kept());
    }

    #[Test]
    public function an_import_does_not_fail_over_the_events(): void {
        $this->requireDisposableDatabase();
        $this->send($this->hit('15:41:50', 2, 3));
        DB::query('RENAME TABLE %n TO %n', 'game_events', 'game_events_away');
        try {
            $code = $this->import((string) file_get_contents(self::GAME));
        } finally {
            DB::query('RENAME TABLE %n TO %n', 'game_events_away', 'game_events');
        }

        // The events are still there for the next import
        $this->importAgain((string) file_get_contents(self::GAME));
        self::assertCount(1, self::stored($code));
    }

    /** Turn LAC_UNIFIED_GAMES, and make the services that hold it again. */
    private function unified(bool $on): void {
        $container = App::getContainer();
        $holders = [
            UnifiedGamesSwitch::class,
            ImportResultFileCommandHandler::class,
            ResultFileImporter::class,
            ResultFileImportFinalizer::class,
            ResultFileRewriteCheck::class,
            GameTimelines::class,
            LiveEventIntake::class,
            AgentMessageHandler::class,
            AgentResultUploader::class,
            CommandBusResultImportDispatcher::class,
            CommandBus::class,
            AgentEndpoint::class,
        ];
        foreach ($holders as $type) {
            foreach ($container->findByType($type) as $name) {
                $container->removeService($name);
            }
        }
        $container->addService('game.unifiedSwitch', new UnifiedGamesSwitch($on));
    }

    /** Upload the result file as the agent does and import it. */
    private function import(string $content): string {
        $response = InProcessClient::send(
            'POST',
            '/api/agent/v0/results?process=sync',
            $content,
            ['X-Device-Token' => $this->agent->token, 'X-Result-File' => self::FILE, 'X-Result-Hash' => hash('sha256', $content), 'Content-Type' => 'application/octet-stream'],
        );
        $result = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertSame('imported', $result['status'] ?? null, (string) $response->getBody());
        $code = $result['game'];
        self::assertIsString($code);
        $this->codes[] = $code;

        return $code;
    }

    /** The same content imported once more, as an operator forces it. */
    private function importAgain(string $content): void {
        $factory = App::getServiceByType(ResultFileVersionFactory::class);
        $bus = App::getServiceByType(CommandBus::class);
        self::assertInstanceOf(ResultFileVersionFactory::class, $factory);
        self::assertInstanceOf(CommandBus::class, $bus);
        $state = DB::select(ResultFileImportStateRepository::TABLE, '*')->where('path_hash = %s', sha1(self::PATH))->fetch(cache: false);
        self::assertNotNull($state);
        $version = $factory->fromMetadata(self::PATH, (int) $state->seen_mtime, strlen($content), hash('sha256', $content));
        $result = $bus->dispatch(new ImportResultFileCommand(
            path: $version->path,
            pathHash: $version->pathHash,
            system: 'evo5',
            mtime: $version->mtime,
            size: $version->size,
            contentHash: $version->contentHash,
            version: $version->version,
            content: $content,
            force: true,
        ));
        self::assertSame('imported', $result->event, (string) $result->error);
    }

    private function gameCode(): ?string {
        $code = DB::query('SELECT [game_code] FROM %n WHERE [game_code] IS NOT NULL LIMIT 1', LiveEventArchive::TABLE)->fetchSingle();

        return is_string($code) ? $code : null;
    }

    private function kept(): int {
        return (int) DB::query('SELECT COUNT(*) FROM %n', LiveEventArchive::TABLE)->fetchSingle();
    }

    private function timelines(string $later, RecordingLogger $logger): GameTimelines {
        $repository = App::getServiceByType(TimelineRepository::class);
        $systems = App::getServiceByType(LiveSystemDirectory::class);
        $locks = App::getServiceByType(LockFactory::class);
        self::assertInstanceOf(TimelineRepository::class, $repository);
        self::assertInstanceOf(LiveSystemDirectory::class, $systems);
        self::assertInstanceOf(LockFactory::class, $locks);

        return new GameTimelines(new LiveEventArchive(), $repository, $systems, $locks, new MockClock((new MockClock())->now()->modify($later)), $logger);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function stored(string $code): array {
        $repository = App::getServiceByType(TimelineRepository::class);
        self::assertInstanceOf(TimelineRepository::class, $repository);

        return array_map(static fn (GameEvent $event): array => $event->toRow(), $repository->find($code)?->events ?? []);
    }

    private static function completeness(string $code): ?HitCompleteness {
        $repository = App::getServiceByType(TimelineRepository::class);
        self::assertInstanceOf(TimelineRepository::class, $repository);

        return $repository->completeness($code);
    }

    /**
     * A message of the agent, observed at the console's local time.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function event(string $event, array $data, string $time, string $gameStart = '2018-01-15T15:41:39'): array {
        $zoned = ($event === 'power' || $event === 'pods' || $event === 'lives') ? '+01:00' : '';

        return [
            'type'      => 'liveEvent',
            'seq'       => ++$this->seq,
            'at'        => (new DateTimeImmutable('2018-01-15T' . $time . '+01:00'))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z'),
            'gameSeq'   => 1,
            'game'      => self::FILE,
            'gameStart' => $gameStart,
            'event'     => $event,
            'data'      => ['at' => '2018-01-15T' . $time . $zoned] + $data,
        ];
    }

    /** @return array<string, mixed> */
    private function phase(string $phase, string $time): array {
        return $this->event('phase', ['phase' => $phase], $time);
    }

    /** @return array<string, mixed> */
    private function hit(string $time, int $shooter, int $target, bool $late = false, string $gameStart = '2018-01-15T15:41:39', int $gameSeq = 1): array {
        return ['gameSeq' => $gameSeq] + $this->event('hit', ['shooter' => $shooter, 'target' => $target] + ($late ? ['late' => true] : []), $time, $gameStart);
    }

    /** @return array<string, mixed> */
    private function power(string $time, int $vest, string $power, bool $on): array {
        return $this->event('power', ['vest' => $vest, 'power' => $power, 'on' => $on, 'pod' => 59], $time);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function lives(string $time, array $data): array {
        return $this->event('lives', $data, $time);
    }

    /** @return array<string, mixed> */
    private function pods(string $time): array {
        return $this->event('pods', ['pods' => [['unit' => 59, 'name' => 'Mine', 'profile' => 'Mine', 'hits' => 3, 'powers' => [['power' => 'shield', 'strength' => 25]]]]], $time);
    }

    /**
     * @param array<string, mixed> ...$messages
     */
    private function send(array ...$messages): ResponseInterface {
        return InProcessClient::send(
            'POST',
            '/api/agent/v0/messages',
            implode('', array_map(static fn (array $message): string => json_encode($message, JSON_THROW_ON_ERROR) . "\n", $messages)),
            ['X-Device-Token' => $this->agent->token, 'Content-Type' => 'application/x-ndjson'],
        );
    }

    private function clearLive(): void {
        $redis = App::getServiceByType(Redis::class);
        self::assertInstanceOf(Redis::class, $redis);
        $keys = $redis->keys('lac:live:' . self::SYSTEM_ID . ':*');
        if (is_array($keys) && $keys !== []) {
            $redis->del($keys);
        }
    }
}
