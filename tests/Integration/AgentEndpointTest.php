<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Agent\AgentSystems;
use App\Agent\Results\AgentResultUploader;
use App\Agent\Results\ResultFileChecker;
use App\Agent\Results\ResultImportDispatcher;
use App\Core\App;
use App\Core\Info;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use App\Devices\IssuedToken;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\Game;
use App\Http\Controllers\Api\AgentEndpoint;
use App\Models\System;
use App\Services\ResultFileImportStateRepository;
use App\Services\ResultFileVersionFactory;
use App\Services\ResultPrintService;
use App\Services\ResultsPrecacheService;
use App\Tools\ResultParsing\Evo5\ResultsParser;
use Lsr\Db\DB;
use Lsr\Orm\Exceptions\ModelNotFoundException;
use Lsr\Roadrunner\Tasks\TaskProducer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Redis;
use Tests\Support\Agent\RecordingResultImportDispatcher;
use Tests\Support\InProcessClient;

/**
 * The agent endpoint (LAC-34) through the real application: token authentication, the handshake and connection state,
 * and the result upload that takes the same import path as the results directory.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`. The devices,
 * the import state rows and the games this test creates are removed again.
 */
final class AgentEndpointTest extends TestCase
{
    private const int SYSTEM_ID = 1;
    private const string GOLDEN = __DIR__ . '/../Golden/games/';
    /** A finished solo game with players. */
    private const string PLAYED = 'evo5-0504006-0615_archive-2-solo-dubstep.game';
    /** A finished game in which no pack was downloaded (`GAME[4]` is 0). */
    private const string EMPTY = 'evo5-0504013-0571-0-team-default.game';

    private IssuedToken $agent;
    private object $precache;
    /** @var array<string, object> */
    private array $restore = [];
    /** @var list<string> */
    private array $importedCodes = [];
    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void {
        try {
            System::get(self::SYSTEM_ID);
        } catch (ModelNotFoundException) {
            self::fail('System ' . self::SYSTEM_ID . ' is missing: run `php bin/console install` on the test database.');
        }
        $registry = App::getServiceByType(DeviceRegistry::class);
        self::assertInstanceOf(DeviceRegistry::class, $registry);
        $this->agent = $registry->register(DeviceType::AGENT, 'integration test', self::SYSTEM_ID);
        Info::set('evo5-game-started', null);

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
    }

    protected function tearDown(): void {
        $container = App::getContainer();
        $container->removeService('resultPrecache');
        $container->addService('resultPrecache', $this->precache);
        foreach ($this->restore as $name => $service) {
            $container->removeService($name);
            $container->addService($name, $service);
        }
        $this->restore = [];
        foreach ($this->importedCodes as $code) {
            GameFactory::getByCode($code)?->delete();
        }
        foreach ($this->paths as $path) {
            DB::delete(ResultFileImportStateRepository::TABLE, ['path_hash = %s', sha1($path)]);
        }
        DB::delete('devices', ['id_device = %i', $this->agent->device->id]);
        Info::set('evo5-game-started', null);
    }

    #[Test]
    public function a_call_without_a_valid_token_is_refused(): void {
        foreach ([null, 'garbage', '1.' . str_repeat('a', 43)] as $token) {
            $headers = $token === null ? [] : ['X-Device-Token' => $token];
            self::assertSame(401, $this->post('/api/agent/v0/messages', '', $headers)->getStatusCode());
            self::assertSame(401, $this->post('/api/agent/v0/results', 'x', $headers + ['X-Result-File' => '0001.game'])->getStatusCode());
        }
    }

    #[Test]
    public function a_revoked_token_is_refused(): void {
        $registry = App::getServiceByType(DeviceRegistry::class);
        self::assertInstanceOf(DeviceRegistry::class, $registry);
        $registry->revoke($this->agent->device->id);

        self::assertSame(401, $this->post('/api/agent/v0/messages', '', $this->auth())->getStatusCode());
    }

    #[Test]
    public function the_handshake_opens_the_connection_the_ui_shows(): void {
        $response = $this->post(
            '/api/agent/v0/messages',
            self::ndjson(
                ['type' => 'hello', 'v' => 0, 'agent' => 'lac-agent 0.1.0 windows/386', 'system' => 'Evo5', 'run' => 'r1'],
                ['type' => 'state', 'console' => 'ARMED', 'phase' => 'setup', 'game' => '0259.game', 'source' => 'bus'],
                ['type' => 'ping', 'at' => '2026-12-22T10:00:00.000Z'],
            ),
            $this->auth(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('application/x-ndjson', $response->getHeaderLine('Content-Type'));
        $answers = array_map(
            static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_values(array_filter(explode("\n", (string) $response->getBody()))),
        );
        self::assertSame(['welcome', 'pong'], array_column($answers, 'type'));
        self::assertSame(15, $answers[0]['heartbeatSeconds']);

        $status = self::json($this->get('/api/agents'));
        $agent = $status['agents'][0];
        self::assertSame(self::SYSTEM_ID, $agent['system']['id']);
        self::assertSame('online', $agent['state']);
        self::assertSame('ARMED', $agent['console']);
        self::assertSame('setup', $agent['phase']);
        self::assertSame('lac-agent 0.1.0 windows/386', $agent['agent']);
    }

    #[Test]
    public function a_system_without_an_agent_shows_as_none_and_a_silent_one_as_offline(): void {
        $agents = self::json($this->get('/api/agents'))['agents'];

        self::assertSame('offline', $agents[0]['state'], 'registered, never connected');

        $registry = App::getServiceByType(DeviceRegistry::class);
        self::assertInstanceOf(DeviceRegistry::class, $registry);
        $registry->revoke($this->agent->device->id);
        self::assertSame('none', self::json($this->get('/api/agents'))['agents'][0]['state']);
    }

    #[Test]
    public function an_uploaded_game_is_imported_once(): void {
        $body = $this->golden(self::PLAYED);

        $first = $this->upload('0615.game', $body);
        self::assertSame(201, $first->getStatusCode(), (string) $first->getBody());
        $result = self::json($first);
        self::assertSame('imported', $result['status']);
        self::assertSame(hash('sha256', $body), $result['hash']);
        self::assertIsString($result['game']);
        $this->importedCodes[] = $result['game'];
        $game = GameFactory::getByCode($result['game']);
        self::assertNotNull($game);
        self::assertGreaterThan(0, count($game->players));

        // The same bytes again (the agent's retry after a lost answer) are not a second game.
        $second = $this->upload('0615.game', $body);
        self::assertSame(200, $second->getStatusCode());
        self::assertSame('duplicate', self::json($second)['status']);
        self::assertSame(1, DB::select('evo5_games', 'COUNT(*)')->where('code = %s', $result['game'])->fetchSingle(false));
    }

    #[Test]
    public function a_queued_upload_is_answered_at_once_and_carries_the_file_inline(): void {
        $body = $this->golden(self::PLAYED);
        $dispatcher = $this->recordQueue();

        $response = $this->post('/api/agent/v0/results', $body, $this->auth() + ['X-Result-File' => '0615.game']);
        $this->paths[] = $this->pathOf('0615.game');

        self::assertSame(202, $response->getStatusCode());
        self::assertSame('queued', self::json($response)['status']);
        self::assertCount(1, $dispatcher->queued);
        $command = $dispatcher->queued[0];
        self::assertSame($body, $command->content, 'The job needs no access to the PC\'s share.');
        self::assertSame(hash('sha256', $body), $command->contentHash);
        self::assertSame('evo5', $command->system);
        $state = DB::select(ResultFileImportStateRepository::TABLE, '*')
            ->where('path_hash = %s', sha1($this->pathOf('0615.game')))
            ->fetch(false);
        self::assertNotNull($state);
        self::assertSame('queued', $state['status']);
        self::assertSame($command->version, $state['seen_version']);

        // The agent's retry while the job waits is not queued a second time.
        $again = $this->post('/api/agent/v0/results', $body, $this->auth() + ['X-Result-File' => '0615.game']);
        self::assertSame(200, $again->getStatusCode());
        self::assertSame('duplicate', self::json($again)['status']);
        self::assertCount(1, $dispatcher->queued);
    }

    #[Test]
    public function a_wrong_hash_or_an_unreadable_file_is_not_imported(): void {
        $body = $this->golden(self::PLAYED);

        self::assertSame(412, $this->upload('0615.game', $body, hash: str_repeat('0', 64))->getStatusCode());
        self::assertSame(422, $this->upload('0615_error-1.game', 'SITE{no-such-console}#')->getStatusCode());
        self::assertSame(400, $this->upload('0000.game', $body)->getStatusCode());
    }

    #[Test]
    public function an_empty_game_is_accepted_and_ends_the_running_game(): void {
        $body = $this->golden(self::EMPTY);
        $path = $this->pathOf('0571.game');
        $this->paths[] = $path;

        // The console had loaded and started that game: the screens show it as the running game.
        $parser = App::getService('result.parser.evo5');
        self::assertInstanceOf(ResultsParser::class, $parser);
        $parser->setSource($path, $body, time());
        $running = $parser->parse();
        self::assertInstanceOf(Game::class, $running);
        Info::set('evo5-game-started', $running);
        self::assertInstanceOf(Game::class, Info::get('evo5-game-started', useCache: false));

        $response = $this->upload('0571.game', $body);

        self::assertSame(200, $response->getStatusCode());
        $answer = self::json($response);
        self::assertSame('skipped', $answer['status']);
        self::assertSame('empty', $answer['event']);
        self::assertNull(Info::get('evo5-game-started', useCache: false), 'The empty game ended the running game.');
        // And it is not imported again when the agent sends it again.
        self::assertSame('duplicate', self::json($this->upload('0571.game', $body))['status']);
    }

    private function recordQueue(): RecordingResultImportDispatcher {
        $container = App::getContainer();
        $inner = App::getServiceByType(ResultImportDispatcher::class);
        self::assertInstanceOf(ResultImportDispatcher::class, $inner);
        $dispatcher = new RecordingResultImportDispatcher($inner);
        $this->restore['agent.resultUploader'] = App::getService('agent.resultUploader');
        $uploader = new AgentResultUploader(
            App::getServiceByType(AgentSystems::class),
            App::getServiceByType(ResultFileChecker::class),
            App::getServiceByType(ResultFileVersionFactory::class),
            App::getServiceByType(ResultFileImportStateRepository::class),
            $dispatcher,
            App::getServiceByType(ClockInterface::class),
        );
        $container->removeService('agent.resultUploader');
        $container->addService('agent.resultUploader', $uploader);
        // The controller keeps the uploader it was built with: let it be built again.
        foreach ($container->findByType(AgentEndpoint::class) as $name) {
            $this->restore[$name] = $container->getService($name);
            $container->removeService($name);
        }
        return $dispatcher;
    }

    private function pathOf(string $file): string {
        return 'agent://' . self::SYSTEM_ID . '/' . $file;
    }

    private function golden(string $file): string {
        $content = file_get_contents(self::GOLDEN . $file);
        self::assertIsString($content);
        return $content;
    }

    /**
     * @return array<string, string>
     */
    private function auth(): array {
        return ['X-Device-Token' => $this->agent->token];
    }

    private function upload(string $file, string $body, ?string $hash = null): ResponseInterface {
        $path = $this->pathOf($file);
        $this->paths[] = $path;
        return $this->post(
            '/api/agent/v0/results?process=sync',
            $body,
            $this->auth() + ['X-Result-File' => $file, 'X-Result-Hash' => $hash ?? hash('sha256', $body)],
        );
    }

    /**
     * @param array<string, string> $headers
     */
    private function post(string $path, string $body, array $headers = []): ResponseInterface {
        return InProcessClient::send('POST', $path, $body, $headers + ['Content-Type' => 'application/octet-stream']);
    }

    private function get(string $path): ResponseInterface {
        return InProcessClient::send('GET', $path);
    }

    /**
     * @param array<string, mixed> ...$messages
     */
    private static function ndjson(array ...$messages): string {
        return implode('', array_map(static fn (array $m): string => json_encode($m, JSON_THROW_ON_ERROR) . "\n", $messages));
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(ResponseInterface $response): array {
        $data = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        return $data;
    }
}
