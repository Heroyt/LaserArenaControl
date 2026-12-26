<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\Info;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use App\Devices\IssuedToken;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Vest;
use App\Http\Controllers\Settings\Settings;
use App\Packs\PackRepository;
use App\Services\EventService;
use App\Services\ResultFileImportStateRepository;
use App\Services\ResultPrintService;
use App\Services\ResultsPrecacheService;
use App\Tools\GameLoading\LasermaxxLoadData;
use DateTimeImmutable;
use Lsr\Db\DB;
use Lsr\Roadrunner\Tasks\TaskProducer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Redis;
use Tests\Support\InProcessClient;

/**
 * The state of the packs through the real application: the agent's `packs` message and `noShots` events, a result file
 * that lacks a loaded pack, and what the pages show of them.
 *
 * Needs the database installed and Redis; run with `composer test:integration`. Everything this test creates is removed.
 */
final class PackHealthTest extends TestCase
{
    private const int SYSTEM_ID = 1;
    private const string PLAYED = __DIR__ . '/../Golden/games/evo5-0504006-0615_archive-2-solo-dubstep.game';

    private IssuedToken $agent;
    private object $precache;
    /** @var list<int> */
    private array $vests = [];
    /** @var list<string> */
    private array $codes = [];
    private string $file = '';
    private int $seq = 0;

    protected function setUp(): void {
        $registry = App::getServiceByType(DeviceRegistry::class);
        self::assertInstanceOf(DeviceRegistry::class, $registry);
        $this->agent = $registry->register(DeviceType::AGENT, 'pack health test', self::SYSTEM_ID);
        foreach ([2, 3] as $number) {
            DB::insert('system_vests', ['id_system' => self::SYSTEM_ID, 'vest_num' => $number, 'status' => 'ok', 'type' => 'vest']);
            $this->vests[$number] = DB::getInsertId();
        }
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
        $this->forget();
    }

    protected function tearDown(): void {
        $container = App::getContainer();
        $container->removeService('resultPrecache');
        $container->addService('resultPrecache', $this->precache);
        foreach ($this->codes as $code) {
            GameFactory::getByCode($code)?->delete();
        }
        if ($this->file !== '') {
            DB::delete(ResultFileImportStateRepository::TABLE, ['path_hash = %s', sha1($this->file)]);
        }
        DB::delete('system_vests', ['id_vest IN %in', array_values($this->vests)]);
        DB::delete('devices', ['id_device = %i', $this->agent->device->id]);
        $this->forget();
        // The new game page remembers its system for the session the tests share.
        App::getInstance()->session->delete('active_lg_system');
    }

    private function forget(): void {
        foreach ([PackRepository::BATTERIES, PackRepository::CONSOLE, PackRepository::GAMES, PackRepository::SERVICE] as $table) {
            DB::delete($table, ['id_system = %i', self::SYSTEM_ID]);
        }
        DB::delete('live_events', ['system_id = %i', self::SYSTEM_ID]);
        if ($this->codes !== []) {
            DB::delete('game_events', ['game_code IN %in', $this->codes]);
            DB::delete('game_timelines', ['game_code IN %in', $this->codes]);
        }
        Info::set('packs-console-level-' . self::SYSTEM_ID, null);
        Info::set('evo5-game-started', null);
    }

    #[Test]
    public function without_an_agent_the_pages_show_nothing_new(): void {
        $registry = App::getServiceByType(DeviceRegistry::class);
        self::assertInstanceOf(DeviceRegistry::class, $registry);
        $registry->revoke($this->agent->device->id);

        self::assertFalse($this->newGameProps()['features']['packs']);
        // The page then says that a system with an agent is needed.
        self::assertNull($this->overview()['system']);
        self::assertSame([], $this->overview()['rows']);
    }

    /**
     * @param bool $leftOut The console left vest 3 out of the file altogether, as the EVO-6 console of 2026 does: only
     *                      LAC's note in the group line still names it
     */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function the_level_drop_outs_and_lost_results_reach_the_pages(bool $leftOut): void {
        // Played two minutes ago, after the level was read.
        $started = time() - 120;
        $this->send(
            ['type' => 'hello', 'v' => 0, 'system' => (string) self::SYSTEM_ID, // A run of its own: the live state of an earlier run stays in Redis.
                'run' => 'pack-test-' . bin2hex(random_bytes(4)), 'capabilities' => ['liveEvent', 'packs']],
            ['type' => 'packs', 'at' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 600), 'warnAt' => 3, 'packs' => [
                ['vest' => 2, 'battery' => 7, 'available' => true],
                ['vest' => 3, 'battery' => 9, 'available' => true],
            ]],
        );
        // System Use as the staff had it open before the game.
        $this->send(['type' => 'packs', 'at' => gmdate('Y-m-d\TH:i:s.000\Z', $started - 600), 'source' => 'system-use', 'packs' => [
            ['vest' => 2, 'battery' => 7, 'lastContact' => gmdate('Y-m-d\TH:i:s\Z', $started - 600)],
        ]]);
        // Vest 2 says it fired no shots before its first hit (nothing) and after it (a drop-out).
        $this->send(
            $this->event('noShots', ['vest' => 2], $started, 5),
            $this->event('hit', ['shooter' => 2, 'target' => 3], $started, 8),
            $this->event('noShots', ['vest' => 2], $started, 12),
        );
        self::assertCount(1, $this->signs()['vests'][2]['reasons'], 'The level; the drop-outs come with the game');
        $props = $this->newGameProps();
        self::assertSame([self::SYSTEM_ID, true], [$props['system'], $props['features']['packs']]);

        // The pack was charged: the battery reason goes.
        self::assertSame(200, $this->post('/settings/packs/' . $this->vests[2] . '/charged')->getStatusCode());
        self::assertSame([], $this->signs()['vests']);
        // The same level read again is a newer reading: the sign is back.
        sleep(1);
        $this->send(['type' => 'packs', 'at' => gmdate('Y-m-d\TH:i:s.000\Z'), 'warnAt' => 3, 'packs' => [['vest' => 2, 'battery' => 7]]]);
        self::assertTrue($this->signs()['vests'][2]['battery'] ?? false);
        self::assertSame(200, $this->post('/settings/packs/' . $this->vests[2] . '/charged')->getStatusCode());

        // A game whose file has no results of the loaded vest 3: its level is the last known one.
        $body = (string) file_get_contents(self::PLAYED);
        $body = (string) preg_replace($leftOut ? '/^(PACK|PACKX|PACKY|HITS)\{3,.*\R/m' : '/^(PACKX|PACKY)\{3,.*\R/m', '', $body);
        if ($leftOut) {
            $note = self::note('2-SOLO-Dubstep', $started, [2, 3]);
            $body = (string) preg_replace('/^GROUP\{,[^}]*\}/m', 'GROUP{,' . $note . '}', $body);
        }
        $body = (string) preg_replace('/20\d{12}/', date('YmdHis', $started), $body);
        $this->file = 'agent://' . self::SYSTEM_ID . '/0615.game';
        $response = InProcessClient::send(
            'POST',
            '/api/agent/v0/results?process=sync',
            $body,
            $this->auth() + ['X-Result-File' => '0615.game', 'Content-Type' => 'application/octet-stream'],
        );
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $result = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        $this->codes[] = $result['game'];

        $lost = DB::select(PackRepository::GAMES, '[vest_num], [lost]')
            ->where('[id_system] = %i AND [game_code] = %s', self::SYSTEM_ID, $result['game'])
            ->fetchPairs('vest_num', 'lost');
        self::assertSame([2 => 0, 3 => 1], array_map(intval(...), array_intersect_key($lost, [2 => 0, 3 => 0])));

        // The import stored the game's timeline: its one counted drop-out of vest 2 shows now.
        $signs = $this->signs();
        self::assertSame('check', $signs['vests'][2]['severity']);
        self::assertCount(1, $signs['vests'][2]['reasons']);
        self::assertFalse($signs['vests'][2]['battery']);
        self::assertStringContainsString('(1×)', $signs['vests'][2]['reasons'][0]['text']);

        // A later reading without contacts (the database) does not make the old contact news: not silent since the game.
        $this->send(['type' => 'packs', 'at' => gmdate('Y-m-d\TH:i:s.000\Z'), 'packs' => [['vest' => 2, 'battery' => 7]]]);
        self::assertSame(date('j. n. Y G:i', $started - 600), $this->overview()['contactsReadAt']);
        // An agent that reconnects sends its last reading again: no contact is newer, so nothing was read since.
        $this->send(['type' => 'packs', 'at' => gmdate('Y-m-d\TH:i:s.000\Z'), 'source' => 'system-use', 'packs' => [
            ['vest' => 2, 'battery' => 7, 'lastContact' => gmdate('Y-m-d\TH:i:s\Z', $started - 600)],
        ]]);
        self::assertSame(date('j. n. Y G:i', $started - 600), $this->overview()['contactsReadAt']);

        // What the staff's open System Use says shows on the overview.
        $this->send(['type' => 'packs', 'at' => gmdate('Y-m-d\TH:i:s.000\Z'), 'source' => 'system-use', 'packs' => [
            ['vest' => 2, 'battery' => 7, 'lastContact' => gmdate('Y-m-d\TH:i:s\Z'), 'cableDate' => '2025-03-04'],
        ]]);
        self::assertNotNull($this->overview()['contactsReadAt']);
        self::assertContains('Kabel 4. 3. 2025', $this->row(2)['service']);
        // A vest the staff marked as broken is out of service, not fine.
        DB::update('system_vests', ['status' => 'broken'], ['id_vest = %i', $this->vests[2]]);
        Vest::clearModelCache();
        self::assertSame('out', $this->row(2)['severity']);
        self::assertContains('Ručně označená jako nefunkční.', array_column($this->row(2)['reasons'], 'text'));
        self::assertArrayNotHasKey(2, $this->signs()['vests']);
        DB::update('system_vests', ['status' => 'ok'], ['id_vest = %i', $this->vests[2]]);
        Vest::clearModelCache();

        // The overview names both, and a repair takes the pack's history off.
        self::assertContains('Neposlala výsledky (baterie naposledy 9 z 9).', array_column($this->row(3)['reasons'], 'text'));
        self::assertStringContainsString('neposlala výsledky', $this->signs()['notice']['items'][0]['text'] ?? '');
        // One lost result is not yet "again and again", however good the battery was.
        self::assertSame(
            'Výsledky z této hry jsou ztracené. Před další hrou ji nabijte.',
            $this->signs()['notice']['items'][0]['hint'] ?? '',
        );
        // The third within 30 days, and the level read since: the cable.
        foreach ([1, 2] as $day) {
            DB::insert(PackRepository::GAMES, [
                'id_system' => self::SYSTEM_ID, 'game_code' => 'pack-earlier-' . $day, 'vest_num' => 3, 'results_file' => 'a.game',
                'started_at' => new DateTimeImmutable('@' . ($started - $day * 86400)), 'played_at' => new DateTimeImmutable('@' . ($started - $day * 86400)), 'lost' => 1,
            ]);
        }
        $this->send(['type' => 'packs', 'at' => gmdate('Y-m-d\TH:i:s.000\Z', time() + 10), 'packs' => [['vest' => 3, 'battery' => 9]]]);
        self::assertSame(
            'Výsledky z této hry jsou ztracené. Zkontrolujte kabel a kontakty baterie.',
            $this->signs()['notice']['items'][0]['hint'] ?? '',
        );
        self::assertSame(302, $this->post('/settings/packs/' . $this->vests[3] . '/repaired', '{"parts":["battery"],"note":"nova"}')->getStatusCode());
        self::assertStringNotContainsString('Neposlala výsledky (', implode(' ', array_column($this->row(3)['reasons'], 'text')));
        self::assertSame('nova', $this->row(3)['repair']['note'] ?? null);
        self::assertSame('Baterie', $this->row(3)['repair']['parts'] ?? null);
        // Worst first: what needs a look stands above what is fine.
        $severities = array_column($this->overview()['rows'], 'severity');
        self::assertLessThan(array_search('ok', $severities, true), array_search('check', $severities, true));
    }

    /** What the page saves in place: the answer is data, not a redirect, and the overview shows it. */
    #[Test]
    public function the_page_saves_the_levels_and_the_manual_state(): void {
        $this->send(
            ['type' => 'hello', 'v' => 0, 'system' => (string) self::SYSTEM_ID, 'run' => 'page-' . bin2hex(random_bytes(4)), 'capabilities' => ['packs']],
            ['type' => 'packs', 'at' => gmdate('Y-m-d\TH:i:s.000\Z'), 'warnAt' => 3, 'packs' => [['vest' => 2, 'battery' => 8]]],
        );
        self::assertSame(8, $this->row(2)['level']);
        $ajax = static fn (string $path, string $json): int => InProcessClient::send('POST', $path, $json)->getStatusCode();

        self::assertSame(200, $ajax('/settings/packs/levels', '{"charge":8,"empty":2}'));
        self::assertSame([8, 2], [$this->overview()['thresholds']['charge'], $this->overview()['thresholds']['empty']]);
        self::assertSame('check', $this->row(2)['severity']);
        // An empty field: as on the console.
        self::assertSame(200, $ajax('/settings/packs/levels', '{"charge":7,"empty":null}'));
        self::assertSame([7, null], [$this->overview()['thresholds']['charge'], $this->overview()['thresholds']['empty']]);
        self::assertSame('ok', $this->row(2)['severity']);

        self::assertSame(200, $ajax('/settings/vests', '{"vest":{"' . $this->vests[2] . '":{"status":"broken"}}}'));
        self::assertSame('broken', $this->row(2)['status']);
        self::assertSame(200, $ajax('/settings/vests', '{"vest":{"' . $this->vests[2] . '":{"status":"ok"}}}'));
        self::assertSame('ok', $this->row(2)['status']);
    }

    /** A save of several vests that fails part way: what was saved is announced all the same. */
    #[Test]
    public function vests_saved_before_a_failure_are_announced(): void {
        $events = $this->createMock(EventService::class);
        $events->expects($this->once())->method('trigger')->with('packs-changed', '');
        $container = App::getContainer();
        $hub = $container->findByType(EventService::class)[0];
        // The controller too: it is made again, with the double in its constructor.
        $names = [$hub, ...$container->findByType(Settings::class)];
        $originals = array_combine($names, array_map($container->getService(...), $names));
        array_map($container->removeService(...), $names);
        $container->addService($hub, $events);
        try {
            $response = InProcessClient::send(
                'POST',
                '/settings/vests',
                '{"vest":{"' . $this->vests[2] . '":{"status":"broken"},"999999":{"status":"broken"}}}',
            );
            self::assertSame(400, $response->getStatusCode());
        } finally {
            foreach ($originals as $name => $service) {
                $container->removeService($name);
                $container->addService($name, $service);
            }
        }
        self::assertSame('broken', $this->row(2)['status']);
    }

    /** "Hratelná" is the staff's word, shown on this overview; a finding of the pack itself leads over it. */
    #[Test]
    public function a_playable_vest_is_marked_on_the_overview(): void {
        $this->send(
            ['type' => 'hello', 'v' => 0, 'system' => (string) self::SYSTEM_ID, 'run' => 'play-' . bin2hex(random_bytes(4)), 'capabilities' => ['packs']],
            ['type' => 'packs', 'at' => gmdate('Y-m-d\TH:i:s.000\Z'), 'packs' => [['vest' => 2, 'battery' => 9], ['vest' => 3, 'battery' => 1]]],
        );
        foreach ([2, 3] as $number) {
            self::assertSame(200, InProcessClient::send('POST', '/settings/vests', '{"vest":{"' . $this->vests[$number] . '":{"status":"playable"}}}')->getStatusCode());
        }

        self::assertSame('playable', $this->row(2)['severity']);
        // Its battery is flat: that leads.
        self::assertNotSame('playable', $this->row(3)['severity']);
        self::assertSame('playable', $this->row(3)['status']);
        $severities = array_column($this->overview()['rows'], 'severity');
        $playable = array_search('playable', $severities, true);
        self::assertLessThan($playable, array_search($this->row(3)['severity'], $severities, true));
        if (in_array('ok', $severities, true)) {
            self::assertLessThan(array_search('ok', $severities, true), $playable);
        }
        // The new game page is not told anything new.
        self::assertArrayNotHasKey(2, $this->signs()['vests']);

        foreach ([2, 3] as $number) {
            InProcessClient::send('POST', '/settings/vests', '{"vest":{"' . $this->vests[$number] . '":{"status":"ok"}}}');
        }
        self::assertSame('ok', $this->row(2)['severity']);
    }

    /** "Not heard from since the last game" (D-176): only a reading made after the game can say it. */
    #[Test]
    public function a_pack_is_silent_only_by_a_reading_made_after_its_game(): void {
        $started = time() - 600;
        $read = fn (int $at, int $second, int $third) => $this->send(
            ['type' => 'hello', 'v' => 0, 'system' => (string) self::SYSTEM_ID, 'run' => 'silent-' . bin2hex(random_bytes(4)), 'capabilities' => ['packs']],
            ['type' => 'packs', 'at' => gmdate('Y-m-d\TH:i:s.000\Z', $at), 'source' => 'system-use', 'packs' => [
                ['vest' => 2, 'battery' => 9, 'lastContact' => gmdate('Y-m-d\TH:i:s\Z', $second)],
                ['vest' => 3, 'battery' => 9, 'lastContact' => gmdate('Y-m-d\TH:i:s\Z', $third)],
            ]],
        );
        $read($started - 60, $started - 90, $started - 90);
        $body = (string) preg_replace('/20\d{12}/', date('YmdHis', $started), (string) file_get_contents(self::PLAYED));
        $this->file = 'agent://' . self::SYSTEM_ID . '/0615.game';
        $response = InProcessClient::send(
            'POST',
            '/api/agent/v0/results?process=sync',
            $body,
            $this->auth() + ['X-Result-File' => '0615.game', 'Content-Type' => 'application/octet-stream'],
        );
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $result = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        $this->codes[] = $result['game'];
        $silent = fn (): array => array_keys(array_filter(
            $this->signs()['vests'],
            static fn (array $sign): bool => str_contains(implode(' ', array_column($sign['reasons'], 'text')), 'neozvala'),
        ));

        // The agent reconnects and sends the reading it had from before the game: with its own time, or (an older
        // agent) with the time of sending.
        $read($started - 60, $started - 90, $started - 90);
        self::assertSame([], $silent());
        $read(time(), $started - 90, $started - 90);
        self::assertSame([], $silent());
        // Read anew after the game: vest 2 answered since, vest 3 did not.
        $read(time(), time(), $started - 90);
        self::assertSame([3], $silent());
    }

    /** The console keeps the note of the game loaded before it: its vests were not in this game. */
    #[Test]
    public function a_note_left_from_another_game_names_no_vests_of_this_one(): void {
        $started = time() - 120;
        $body = (string) file_get_contents(self::PLAYED);
        $body = (string) preg_replace('/^GROUP\{,[^}]*\}/m', 'GROUP{,' . self::note('9-T-DM13BM', $started - 1500, [2, 3, 4]) . '}', $body);
        $body = (string) preg_replace('/20\d{12}/', date('YmdHis', $started), $body);
        $this->file = 'agent://' . self::SYSTEM_ID . '/0615.game';
        $response = InProcessClient::send(
            'POST',
            '/api/agent/v0/results?process=sync',
            $body,
            $this->auth() + ['X-Result-File' => '0615.game', 'Content-Type' => 'application/octet-stream'],
        );
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $result = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        $this->codes[] = $result['game'];

        $vests = DB::select(PackRepository::GAMES, '[vest_num], [lost]')
            ->where('[id_system] = %i AND [game_code] = %s', self::SYSTEM_ID, $result['game'])
            ->fetchPairs('vest_num', 'lost');
        self::assertSame([2, 3], array_map(intval(...), array_keys($vests)));
    }

    /**
     * The group note as LAC's loader writes it, of a game loaded a minute before `$started`; the console has changed the
     * players since, so the hash does not match.
     *
     * @param list<int> $vests
     */
    private static function note(string $mode, int $started, array $vests): string {
        return new LasermaxxLoadData(meta: ['hash' => 'changed', 'mode' => $mode, 'loadTime' => $started - 60, 'vests' => $vests])->encodeMeta();
    }

    /**
     * A message of the agent about an event of the running game, `$second` seconds after its start.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function event(string $type, array $data, int $started, int $second): array {
        return [
            'type'      => 'liveEvent',
            'seq'       => ++$this->seq,
            'at'        => gmdate('Y-m-d\TH:i:s.000\Z', $started + $second),
            'gameSeq'   => 1,
            'game'      => '0615.game',
            'gameStart' => date('Y-m-d\TH:i:s', $started),
            'event'     => $type,
            'data'      => ['at' => date('Y-m-d\TH:i:s', $started + $second)] + $data,
        ];
    }

    /**
     * @param array<string, mixed> ...$messages
     */
    private function send(array ...$messages): void {
        $body = implode('', array_map(static fn (array $m): string => json_encode($m, JSON_THROW_ON_ERROR) . "\n", $messages));
        $response = InProcessClient::send(
            'POST',
            '/api/agent/v0/messages',
            $body,
            $this->auth() + ['Content-Type' => 'application/octet-stream'],
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    /**
     * @return array{vests: array<int, array{severity: string, battery: bool, reasons: list<array{text: string}>}>, notice: array{items: list<array{text: string}>}|null}
     */
    private function signs(): array {
        $data = json_decode((string) InProcessClient::send('GET', '/api/packs/' . self::SYSTEM_ID)->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        return $data;
    }

    /**
     * The props of the Vue page "Stav vest", as a first visit carries them.
     *
     * @return array<string, mixed>
     */
    private function overview(): array {
        preg_match('~type="application/json">(.*?)</script>~s', $this->page('/settings/packs'), $script);
        $data = json_decode($script[1] ?? '', true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame('settings/Packs', $data['component']);
        return $data['props'];
    }

    /**
     * @return array<string, mixed> The overview's row of the vest with this number
     */
    private function row(int $number): array {
        $rows = array_column($this->overview()['rows'], null, 'num');
        self::assertArrayHasKey($number, $rows);
        return $rows[$number];
    }

    /**
     * The props of the staff's new game page.
     *
     * @return array<string, mixed>
     */
    private function newGameProps(): array {
        preg_match('~type="application/json">(.*?)</script>~s', $this->page('/'), $script);
        return json_decode($script[1] ?? '', true, flags: JSON_THROW_ON_ERROR)['props'];
    }

    private function page(string $path): string {
        $response = InProcessClient::send('GET', $path, headers: ['X-Requested-With' => null, 'Accept' => 'text/html']);
        self::assertSame(200, $response->getStatusCode(), $path);
        return (string) $response->getBody();
    }

    private function post(string $path, ?string $json = null): ResponseInterface {
        // A form posted without scripts is answered with a redirect.
        return InProcessClient::send('POST', $path, $json, $json === null ? [] : ['X-Requested-With' => null]);
    }

    /**
     * @return array<string, string>
     */
    private function auth(): array {
        return ['X-Device-Token' => $this->agent->token];
    }
}
