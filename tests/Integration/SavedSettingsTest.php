<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\Info;
use App\Core\Workers\JobsWorker;
use App\Core\Workers\SavedSettings;
use App\Cron\CronJob;
use App\DataObjects\Theme;
use App\Services\LaserLiga\LigaApi;
use ArrayObject;
use Lsr\Db\DB;
use Lsr\Roadrunner\Tasks\TaskDispatcherInterface;
use Lsr\Roadrunner\Tasks\TaskPayloadInterface;
use Lsr\Scheduler\SchedulerJobContext;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Spiral\RoadRunner\Jobs\Task\ReceivedTaskInterface;
use Spiral\RoadRunner\Metrics\Metrics;
use Tests\Support\DisposableDatabase;
use Tests\Support\DrivesHttpWorker;
use Tests\Support\RecordingLogger;
use Tracy\Debugger;

/**
 * A saved setting is used from the next request or job on, without a restart.
 *
 * Needs the database (`bin/console install`) and Redis; run with `composer test:integration`.
 */
class SavedSettingsTest extends TestCase
{
    use DisposableDatabase;
    use DrivesHttpWorker;

    private int $outputBuffers;

    private mixed $theme;

    private string $ligaUrl;

    private string $ligaKey;

    protected function setUp(): void {
        $this->outputBuffers = ob_get_level();
        $this->requireDisposableDatabase();
        Debugger::$logDirectory = LOG_DIR;
        $this->theme = Info::get(Theme::INFO_KEY, useCache: false);
        $url = Info::get('liga_api_url', useCache: false);
        $this->ligaUrl = is_string($url) ? $url : '';
        $key = Info::get('liga_api_key', useCache: false);
        $this->ligaKey = is_string($key) ? $key : '';
        Info::set(Theme::INFO_KEY, new Theme('#111111'));
        Info::set('liga_api_url', 'http://127.0.0.1:9/');
        Theme::clearStaticCache();
        self::assertSame('#111111', Theme::get()->primaryColor);
        self::assertInstanceOf(LigaApi::class, App::getService('liga'));
        LigaApi::$instance->reloadSettings();
    }

    protected function tearDown(): void {
        // A RoadRunner worker captures the output while it runs; give it back to PHPUnit.
        while (ob_get_level() > $this->outputBuffers) {
            ob_end_clean();
        }
        Info::set(Theme::INFO_KEY, $this->theme);
        Info::set('liga_api_url', $this->ligaUrl);
        Info::set('liga_api_key', $this->ligaKey);
        Theme::clearStaticCache();
        LigaApi::$instance->reloadSettings();
    }

    public function test_the_next_request_uses_the_saved_settings(): void {
        $responses = [];
        $worker = $this->httpWorker($responses, new RecordingLogger());
        $worker->handleRequest($this->workerRequest('GET', '/settings'));

        // Saved by another process.
        Info::set(Theme::INFO_KEY, new Theme('#aa0011'));
        Info::set('liga_api_url', 'http://127.0.0.1:10/');
        $worker->handleRequest($this->workerRequest('GET', '/settings'));

        self::assertStringContainsString('#aa0011', (string) $responses[1]->getBody());
        self::assertSame('http://127.0.0.1:10/', LigaApi::$instance->url);
    }

    public function test_the_next_job_uses_the_saved_settings(): void {
        $dispatcher = new class implements TaskDispatcherInterface {
            /** @var list<mixed> */
            public array $seen = [];

            public static function getDiName(): string {
                return 'task.test.readsSettings';
            }

            public function process(ReceivedTaskInterface $task, ?TaskPayloadInterface $payload = null): void {
                $this->seen = [Info::get('lac_probe'), Theme::get()->primaryColor, LigaApi::$instance->url];
            }
        };
        $cache = new ReflectionProperty(Info::class, 'info');
        Info::set('lac_probe', 'old');
        $held = $cache->getValue();
        // Saved by another process: this one still holds the value it read before.
        Info::set('lac_probe', 'new');
        $cache->setValue(null, $held);
        Info::set(Theme::INFO_KEY, new Theme('#aa0011'));
        Info::set('liga_api_url', 'http://127.0.0.1:10/');

        App::getContainer()->addService($dispatcher::getDiName(), $dispatcher);
        $worker = App::getService('roadrunner.worker.jobs');
        self::assertInstanceOf(JobsWorker::class, $worker);
        $worker->setLogger(new RecordingLogger());
        $task = $this->createStub(ReceivedTaskInterface::class);
        $task->method('getName')->willReturn($dispatcher::getDiName());
        $task->method('getPayload')->willReturn('');
        try {
            $worker->handleTask($task);
        } finally {
            App::getContainer()->removeService($dispatcher::getDiName());
        }

        self::assertSame(['new', '#aa0011', 'http://127.0.0.1:10/'], $dispatcher->seen);
    }

    public function test_a_failed_read_keeps_the_address_and_key(): void {
        Info::set('liga_api_key', 'key-one');
        SavedSettings::reload();
        $client = $this->ligaClient();
        $job = new readonly class ($this->createStub(Metrics::class)) extends CronJob {
            protected function metricLabel(): string {
                return 'test';
            }

            protected function execute(): void {
            }
        };

        // The settings cannot be read while their table is away.
        DB::query('RENAME TABLE %n TO %n', Info::TABLE, Info::TABLE . '_away');
        try {
            SavedSettings::reload();
            $job->run((new ReflectionClass(SchedulerJobContext::class))->newInstanceWithoutConstructor());
        } finally {
            DB::query('RENAME TABLE %n TO %n', Info::TABLE . '_away', Info::TABLE);
        }

        self::assertSame('http://127.0.0.1:9/', LigaApi::$instance->url);
        self::assertSame('key-one', LigaApi::$instance->apiKey);
        self::assertSame($client, $this->ligaClient());

        Info::set('liga_api_url', 'http://127.0.0.1:10/');
        SavedSettings::reload();
        self::assertSame('http://127.0.0.1:10/', LigaApi::$instance->url);
    }

    public function test_a_valid_address_saved_after_an_invalid_one_is_used(): void {
        Info::set('liga_api_key', 'key-one');
        SavedSettings::reload();
        $client = $this->ligaClient();

        Info::set('liga_api_url', 'http:///example.com');
        Info::set('liga_api_key', 'key-two');
        SavedSettings::reload();

        self::assertSame('http://127.0.0.1:9/', LigaApi::$instance->url);
        self::assertSame('key-one', LigaApi::$instance->apiKey);
        self::assertSame($client, $this->ligaClient());

        Info::set('liga_api_url', 'http://127.0.0.1:10/');
        SavedSettings::reload();
        self::assertSame('http://127.0.0.1:10/', LigaApi::$instance->url);
        self::assertSame('key-two', LigaApi::$instance->apiKey);
        self::assertNotSame($client, $this->ligaClient());
    }

    private function ligaClient(): object {
        $client = (new ReflectionProperty(LigaApi::class, 'client'))->getValue(LigaApi::$instance);
        self::assertIsObject($client);
        return $client;
    }

    public function test_the_next_scheduled_job_uses_the_saved_theme(): void {
        $seen = new ArrayObject();
        $job = new readonly class ($this->createStub(Metrics::class), $seen) extends CronJob {
            public function __construct(Metrics $metrics, private ArrayObject $seen) {
                parent::__construct($metrics);
            }

            protected function metricLabel(): string {
                return 'test';
            }

            protected function execute(): void {
                $this->seen[] = Theme::get()->primaryColor;
            }
        };
        Info::set(Theme::INFO_KEY, new Theme('#aa0011'));

        $job->run((new ReflectionClass(SchedulerJobContext::class))->newInstanceWithoutConstructor());

        self::assertSame(['#aa0011'], $seen->getArrayCopy());
    }
}
