<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveGameState;
use App\Agent\Live\LiveStateStore;
use App\Agent\Live\LiveSystemState;
use App\Agent\Live\RedisLiveStateStore;
use App\Core\App;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use App\Devices\IssuedToken;
use App\Http\Controllers\Api\AgentEndpoint;
use App\Http\Controllers\Api\LiveGame;
use App\Models\System;
use Lsr\Db\DB;
use Nette\DI\Container;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Redis;
use ReflectionProperty;
use Symfony\Component\Clock\MockClock;
use Tests\Support\InProcessClient;

/**
 * The live feed (LAC-90) through the real application and Redis: the agent's `liveEvent` messages arrive over the
 * agent endpoint, the state of the game is stored, and the screens read it at `GET /api/live/{id}`.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`.
 */
final class LiveEventIntakeTest extends TestCase
{
    private const int SYSTEM_ID = 1;

    private IssuedToken $agent;
    private Redis $redis;
    private MockClock $clock;

    protected function setUp(): void {
        System::get(self::SYSTEM_ID);
        $registry = App::getServiceByType(DeviceRegistry::class);
        self::assertInstanceOf(DeviceRegistry::class, $registry);
        $redis = App::getServiceByType(Redis::class);
        self::assertInstanceOf(Redis::class, $redis);
        $this->redis = $redis;
        // The remaining time of a game, and with it the hidden end, is told by the clock: the test moves its own.
        $this->clock = new MockClock('2026-01-01 12:00:00', 'Europe/Prague');
        $this->forgetClockUsers();
        // Put in directly: the container holds `loggerClock` to its final class, the services only to the PSR interface.
        $instances = new ReflectionProperty(Container::class, 'instances');
        $instances->setValue(App::getContainer(), ['loggerClock' => $this->clock] + $instances->getValue(App::getContainer()));
        $this->agent = $registry->register(DeviceType::AGENT, 'live test', self::SYSTEM_ID);
        $this->clearLive();
        $this->send(['type' => 'hello', 'v' => 0, 'system' => '1', 'run' => 'run-a']);
    }

    protected function tearDown(): void {
        $this->clearLive();
        $this->redis->del('lac:agent:' . $this->agent->device->id . ':connection');
        DB::delete('devices', ['id_device = %i', $this->agent->device->id]);
        $this->forgetClockUsers();
    }

    #[Test]
    public function live_events_become_the_state_the_screens_read(): void {
        $body = [
            $this->playing(minutesLeft: 15, game: '0259.game'),
            ['type' => 'liveEvent', 'seq' => 2, 'gameSeq' => 1, 'event' => 'hit', 'data' => ['t' => 5, 'shooter' => 3, 'target' => 5, 'targetTeam' => 1]],
            ['type' => 'liveEvent', 'seq' => 4, 'gameSeq' => 1, 'event' => 'hit', 'data' => ['t' => 8, 'shooter' => 5, 'target' => 3, 'targetTeam' => 0]],
            ['type' => 'liveEvent', 'seq' => 5, 'gameSeq' => 1, 'event' => 'ranking', 'data' => ['ranking' => ['mode' => 'solo', 'players' => [['vest' => 3, 'name' => 'Jana', 'position' => 1]]]]],
            ['type' => 'liveEvent', 'seq' => 6, 'event' => 'peers', 'data' => ['peers' => ['LMXCONSOLE']]],
        ];
        self::assertSame(200, $this->send(...$body)->getStatusCode());
        // The same batch again, as the agent sends it when it never saw the answer.
        self::assertSame(200, $this->send(...$body)->getStatusCode());

        $live = self::json($this->full('?events=1'));
        self::assertSame('run-a', $live['run']);
        self::assertSame(6, $live['lastSeq']);
        self::assertSame(1, $live['lostEvents']);
        self::assertSame(['LMXCONSOLE'], $live['peers']);
        self::assertSame('0259.game', $live['game']['game']);
        self::assertSame('playing', $live['game']['phase']);
        self::assertSame(2, $live['game']['hits']);
        self::assertSame('Jana', $live['game']['ranking']['players'][0]['name']);
        // What the screens draw: worked out by the server at the time of the request.
        self::assertSame('playing', $live['view']['phase']);
        self::assertTrue($live['view']['shown']);
        self::assertSame(900, $live['view']['lengthSeconds']);
        self::assertSame(
            [
                ['vest' => 3, 'name' => 'Jana', 'team' => 0, 'position' => 1, 'code' => null, 'hits' => 1, 'deaths' => 1, 'ownHits' => 0, 'score' => null, 'streak' => 0, 'bestStreak' => 1, 'deadFor' => null, 'hitAt' => null, 'power' => null, 'genitive' => 'Jany', 'gender' => 'f'],
                // Seen only in the hits: the ranking does not name it yet.
                ['vest' => 5, 'name' => '', 'team' => 0, 'position' => null, 'code' => null, 'hits' => 1, 'deaths' => 1, 'ownHits' => 0, 'score' => null, 'streak' => 1, 'bestStreak' => 1, 'deadFor' => null, 'hitAt' => null, 'power' => null, 'genitive' => '', 'gender' => 'o'],
            ],
            $live['view']['players'],
        );
        self::assertSame(['phase', 'hit', 'hit'], array_column($live['events'], 'event'));

        $after = self::json($this->full('?events=1&after=2'));
        self::assertSame([4], array_column($after['events'], 'seq'));
    }

    #[Test]
    public function the_public_read_keeps_the_end_of_a_game_secret(): void {
        $this->send(
            $this->playing(minutesLeft: 2, game: '0259.game'),
            ...self::hits(2, 3),
        );
        $before = self::json($this->full('?events=1'));
        self::assertFalse($before['view']['hidden']);

        // Into the last minute, the hidden end of an installation that set nothing else.
        $this->clock->sleep(61);
        $this->send(...self::hits(4, 4));
        $live = self::json($this->full('?events=1'));

        self::assertTrue($live['view']['hidden']);
        self::assertSame(59, $live['view']['remainingSeconds']);
        // The picture from before the last minute, through Redis: nothing that came after it.
        self::assertTrue($live['view']['frozen']);
        self::assertSame(
            [$before['view']['players'], $before['view']['teams'], 2, $before['events'], $before['lastSeq']],
            [$live['view']['players'], $live['view']['teams'], $live['view']['hits'], $live['events'], $live['lastSeq']],
        );
        self::assertNull($live['game']);

        // The panel of the staff sees it all.
        $staff = self::json($this->full('?events=1&full=1'));
        self::assertSame(3, $staff['view']['hits']);
        self::assertSame('0259.game', $staff['game']['game']);
        self::assertSame(['phase', 'hit', 'hit', 'hit'], array_column($staff['events'], 'event'));

        // Over, and the results not on the screens yet: still a surprise.
        $this->send(['type' => 'liveEvent', 'seq' => 5, 'gameSeq' => 1, 'event' => 'phase', 'data' => ['phase' => 'over']]);
        self::assertNull(self::json($this->full(''))['game']);
    }

    #[Test]
    public function the_screens_name_the_mode_as_the_results_do(): void {
        $ranking = static fn (int $seq, string $mode): array => [
            'type' => 'liveEvent', 'seq' => $seq, 'gameSeq' => 1, 'event' => 'ranking', 'data' => ['ranking' => ['mode' => $mode, 'players' => []]],
        ];
        // A load name of the seeded modes, with the suffixes of variations.
        $this->send($this->playing(), $ranking(2, '1-team-deathmach-10-BM'));
        self::assertSame(lang('Team Deathmatch', domain: 'gameModes'), self::json($this->full(''))['view']['mode']);

        $this->send($ranking(3, '09-NEW-10'));
        self::assertSame('09-NEW-10', self::json($this->full(''))['view']['mode']);
    }

    #[Test]
    public function the_event_list_is_clipped_by_after_and_limit(): void {
        $this->send($this->playing(), ...self::hits(2, 10));

        self::assertSame([4, 5, 6], array_column(self::json($this->full('?events=1&after=3&limit=3'))['events'], 'seq'));
        self::assertSame([10], array_column(self::json($this->full('?events=1&after=9&limit=0'))['events'], 'seq'), 'limit is at least 1');
        self::assertSame([], self::json($this->full('?events=1&after=10'))['events']);
        self::assertArrayNotHasKey('events', self::json($this->full('')));
    }

    #[Test]
    public function the_event_list_of_a_game_and_every_live_key_are_bounded(): void {
        $batches = array_chunk([$this->playing(), ...self::hits(2, LiveStateStore::MAX_EVENTS_PER_GAME + 201)], 300);
        foreach ($batches as $batch) {
            self::assertSame(200, $this->send(...$batch)->getStatusCode());
        }

        $live = self::json($this->full('?events=1'));
        self::assertSame(LiveStateStore::MAX_EVENTS_PER_GAME + 200, $live['game']['hits'], 'the count is of every hit');
        self::assertCount(500, $live['events'], 'a read returns at most 500');

        $keys = $this->redis->keys('lac:live:*');
        self::assertIsArray($keys);
        self::assertCount(3, $keys, 'system, game state and the event list: nothing else');
        foreach ($keys as $key) {
            $ttl = $this->redis->ttl($key);
            self::assertGreaterThan(0, $ttl, $key . ' expires');
            self::assertLessThanOrEqual(RedisLiveStateStore::TTL_SECONDS, $ttl);
        }
        $listKey = array_values(array_filter($keys, static fn (string $k): bool => str_ends_with($k, ':events')))[0];
        self::assertSame(LiveStateStore::MAX_EVENTS_PER_GAME, $this->redis->lLen($listKey));
    }

    #[Test]
    public function a_deeply_nested_payload_is_stored_and_read_back_whole(): void {
        // As deep as an event may be: it went in through the intake and must come out of Redis again.
        $deep = LiveEventIntakeTest::nest(LiveEvent::MAX_DATA_DEPTH - 3);
        $this->send(
            $this->playing(),
            ['type' => 'liveEvent', 'seq' => 2, 'gameSeq' => 1, 'event' => 'hit', 'data' => ['t' => 3, 'extra' => $deep]],
            ['type' => 'liveEvent', 'seq' => 3, 'gameSeq' => 1, 'event' => 'ranking', 'data' => ['ranking' => ['players' => [], 'extra' => $deep]]],
        );

        $live = self::json($this->full('?events=1'));

        self::assertSame(['phase', 'hit'], array_column($live['events'], 'event'), 'the event with the deep payload is not dropped when it is read');
        self::assertSame($deep, $live['events'][1]['data']['extra']);
        self::assertSame($deep, $live['game']['ranking']['extra']);
    }

    #[Test]
    public function an_empty_run_and_a_run_called_none_are_different_games(): void {
        $store = App::getServiceByType(LiveStateStore::class);
        self::assertInstanceOf(LiveStateStore::class, $store);
        foreach (['', 'none'] as $run) {
            $store->commit(
                new LiveSystemState(self::SYSTEM_ID, $run, 1),
                [new LiveGameState(self::SYSTEM_ID, $run, 1, game: 'run-' . ($run === '' ? 'empty' : $run) . '.game')],
                [1 => [new LiveEvent(1, 'hit', ['t' => 1])]],
            );
        }

        self::assertSame('run-empty.game', $store->game(self::SYSTEM_ID, '', 1)?->game);
        self::assertSame('run-none.game', $store->game(self::SYSTEM_ID, 'none', 1)?->game);
        self::assertCount(1, $store->events(self::SYSTEM_ID, '', 1));
        self::assertCount(1, $store->events(self::SYSTEM_ID, 'none', 1));
    }

    /**
     * @return array<string, mixed>
     */
    public static function nest(int $depth): array {
        $value = ['leaf' => 'x'];
        for ($i = 1; $i < $depth; $i++) {
            $value = ['n' => $value];
        }
        return $value;
    }

    #[Test]
    public function a_system_without_live_events_has_an_empty_state(): void {
        $live = self::json($this->full(''));

        self::assertNull($live['game']);
        self::assertNull($live['view']);
        self::assertSame([], $live['peers']);
    }

    /**
     * The first message of a game: it is being played and ends in `$minutesLeft`, by the console's clock.
     *
     * @return array<string, mixed>
     */
    private function playing(int $minutesLeft = 15, ?string $game = null): array {
        $now = $this->clock->now();
        return [
            'type'    => 'liveEvent',
            'seq'     => 1,
            'gameSeq' => 1,
            'game'    => $game,
            'event'   => 'phase',
            'data'    => [
                'phase'      => 'playing',
                'start'      => $now->format('Y-m-d\TH:i:s'),
                'plannedEnd' => $now->modify('+' . $minutesLeft . ' minutes')->format('Y-m-d\TH:i:s'),
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function hits(int $firstSeq, int $lastSeq): array {
        return array_map(
            static fn (int $seq): array => ['type' => 'liveEvent', 'seq' => $seq, 'gameSeq' => 1, 'event' => 'hit', 'data' => ['t' => $seq]],
            range($firstSeq, $lastSeq),
        );
    }

    /** The services that took the clock when they were made are made again. */
    private function forgetClockUsers(): void {
        $container = App::getContainer();
        $names = ['loggerClock', 'agent.status', 'agent.live.games', 'agent.live.intake', 'agent.messages'];
        foreach ([...$names, ...$container->findByType(LiveGame::class), ...$container->findByType(AgentEndpoint::class)] as $name) {
            $container->removeService($name);
        }
    }

    private function full(string $query): ResponseInterface {
        return InProcessClient::send('GET', '/api/live/' . self::SYSTEM_ID . $query);
    }

    private function clearLive(): void {
        $keys = $this->redis->keys('lac:live:' . self::SYSTEM_ID . ':*');
        if (is_array($keys) && $keys !== []) {
            $this->redis->del($keys);
        }
    }

    /**
     * @param array<string, mixed> ...$messages
     */
    private function send(array ...$messages): ResponseInterface {
        return InProcessClient::send(
            'POST',
            '/api/agent/v0/messages',
            implode('', array_map(static fn (array $m): string => json_encode($m, JSON_THROW_ON_ERROR) . "\n", $messages)),
            ['X-Device-Token' => $this->agent->token, 'Content-Type' => 'application/x-ndjson'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(ResponseInterface $response): array {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        return $data;
    }
}
