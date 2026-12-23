<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\Workers\HttpWorker;
use App\Core\Workers\JobsWorker;
use App\Core\Workers\OpenTransaction;
use App\Cron\CronJob;
use Lsr\Core\Requests\RequestFactory;
use Lsr\Db\DB;
use Lsr\Interfaces\RequestInterface;
use Lsr\Roadrunner\Tasks\TaskDispatcherInterface;
use Lsr\Roadrunner\Tasks\TaskPayloadInterface;
use Lsr\Scheduler\SchedulerJobContext;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunner\Jobs\Task\ReceivedTaskInterface;
use Spiral\RoadRunner\Metrics\Metrics;
use Tests\Support\DisposableDatabase;
use Tests\Support\RecordingLogger;
use Tracy\Debugger;

/**
 * What is saved after a failed request or job is kept.
 *
 * Needs the database (`bin/console install`) and Redis; run with `composer test:integration`.
 */
class OpenTransactionTest extends TestCase
{
    use DisposableDatabase;

    private const string PREFIX = 'open-transaction-';

    private const string LOGGED = 'A database transaction was left open and was rolled back after ';

    private RecordingLogger $logger;

    private int $outputBuffers;

    protected function setUp(): void {
        $this->outputBuffers = ob_get_level();
        $this->requireDisposableDatabase();
        $this->logger = new RecordingLogger();
        Debugger::$logDirectory = LOG_DIR;
        $this->deleteGroups();
    }

    protected function tearDown(): void {
        // A RoadRunner worker captures the output while it runs; give it back to PHPUnit.
        while (ob_get_level() > $this->outputBuffers) {
            ob_end_clean();
        }
        $this->deleteGroups();
    }

    public function test_a_save_after_a_failed_request_is_kept(): void {
        $responses = [];
        $worker = $this->httpWorker($responses);

        // A date that does not exist: the request fails in the middle of saving the print settings.
        $worker->handleRequest($this->post('/settings/print', [
            'default-template' => 'default',
            'default-style'    => 1,
            'styles'           => [1 => ['name' => 'S', 'primary' => '#000000', 'dark' => '#000000', 'light' => '#ffffff']],
            'dateRange'        => [['style' => 1, 'dates' => '99.99.2026 - 99.99.2026']],
        ]));
        $worker->handleRequest($this->post('/gameGroups', ['name' => self::PREFIX . 'after-request']));

        self::assertSame([500, 200], array_map(static fn (ResponseInterface $r) => $r->getStatusCode(), $responses));
        self::assertSame([self::LOGGED . 'POST /settings/print.'], $this->loggedTransactions());
        self::assertSame(1, $this->savedGroups(self::PREFIX . 'after-request'));
    }

    public function test_a_normal_request_is_saved_as_before(): void {
        $responses = [];
        $this->httpWorker($responses)
            ->handleRequest($this->post('/gameGroups', ['name' => self::PREFIX . 'normal']));

        self::assertSame(200, $responses[0]->getStatusCode());
        self::assertSame([], $this->loggedTransactions());
        self::assertSame(1, $this->savedGroups(self::PREFIX . 'normal'));
    }

    public function test_a_save_after_a_failed_job_is_kept(): void {
        $dispatcher = new class implements TaskDispatcherInterface {
            public static function getDiName(): string {
                return 'task.test.failsWhileSaving';
            }

            public function process(ReceivedTaskInterface $task, ?TaskPayloadInterface $payload = null): void {
                DB::getConnection()->begin();
                // A nested level as well: both are ended.
                DB::getConnection()->begin();
                DB::insert('game_groups', ['name' => 'open-transaction-lost']);
                throw new RuntimeException('The job fails');
            }
        };
        App::getContainer()->addService($dispatcher::getDiName(), $dispatcher);
        $worker = App::getService('roadrunner.worker.jobs');
        self::assertInstanceOf(JobsWorker::class, $worker);
        $worker->setLogger($this->logger);
        $task = $this->createStub(ReceivedTaskInterface::class);
        $task->method('getName')->willReturn($dispatcher::getDiName());
        $task->method('getPayload')->willReturn('');

        try {
            $worker->handleTask($task);
        } finally {
            App::getContainer()->removeService($dispatcher::getDiName());
        }
        DB::insert('game_groups', ['name' => self::PREFIX . 'after-job']);

        self::assertSame([self::LOGGED . 'the job ' . $dispatcher::getDiName() . '.'], $this->loggedTransactions());
        self::assertSame(1, $this->savedGroups(self::PREFIX . 'after-job'));
        self::assertSame(0, $this->savedGroups(self::PREFIX . 'lost'));
    }

    public function test_a_save_after_a_failed_scheduled_job_is_kept(): void {
        $job = new readonly class ($this->createStub(Metrics::class)) extends CronJob {
            protected function metricLabel(): string {
                return 'test';
            }

            protected function execute(): void {
                DB::getConnection()->begin();
                DB::insert('game_groups', ['name' => 'open-transaction-lost']);
                throw new RuntimeException('The job fails');
            }
        };

        $job->run((new ReflectionClass(SchedulerJobContext::class))->newInstanceWithoutConstructor());
        DB::insert('game_groups', ['name' => self::PREFIX . 'after-scheduled-job']);

        self::assertSame(1, $this->savedGroups(self::PREFIX . 'after-scheduled-job'));
        self::assertSame(0, $this->savedGroups(self::PREFIX . 'lost'));
    }

    /**
     * @param list<ResponseInterface> $responses Filled with what the worker answers
     */
    private function httpWorker(array &$responses): HttpWorker {
        $worker = App::getService('roadrunner.worker.http');
        self::assertInstanceOf(HttpWorker::class, $worker);
        $psr7 = $this->createStub(PSR7Worker::class);
        $psr7->method('respond')->willReturnCallback(static function (ResponseInterface $response) use (&$responses): void {
            $responses[] = $response;
        });
        new ReflectionProperty(\Lsr\Roadrunner\Workers\HttpWorker::class, 'psr7')->setValue($worker, $psr7);
        $worker->setLogger($this->logger);
        return $worker;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(string $path, array $body): RequestInterface {
        $factory = new Psr17Factory();
        $request = $factory->createServerRequest('POST', 'https://localhost' . $path)
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'application/json')
            ->withBody($factory->createStream((string) json_encode($body)));
        $requestFactory = App::getServiceByType(RequestFactory::class);
        self::assertInstanceOf(RequestFactory::class, $requestFactory);
        return $requestFactory->fromPsrRequest($request);
    }

    public function test_a_transaction_after_a_failed_rollback_is_stored(): void {
        DB::getConnection()->begin();
        DB::getConnection()->begin();
        // Without its savepoint the nested level cannot be rolled back.
        DB::getConnection()->query('RELEASE SAVEPOINT %n', 'lsr_nested_1');

        OpenTransaction::rollback($this->logger, 'the test');
        DB::getConnection()->transaction(static function (): bool {
            DB::insert('game_groups', ['name' => 'open-transaction-after-failed-rollback']);
            return true;
        });

        self::assertSame(
            [self::LOGGED . 'the test.', 'A database transaction was left open and could not be rolled back after the test.'],
            $this->loggedTransactions(),
        );
        self::assertSame(1, $this->savedGroups(self::PREFIX . 'after-failed-rollback'));
    }

    /**
     * @return list<string>
     */
    private function loggedTransactions(): array {
        $messages = [];
        foreach ($this->logger->records as $record) {
            if ($record['level'] === 'error' && str_contains($record['message'], 'transaction')) {
                $messages[] = $record['message'];
            }
        }
        return $messages;
    }

    /** Counted on a new connection: only what was really saved is there */
    private function savedGroups(string $name): int {
        DB::getConnection()->connection->disconnect();
        return (int) DB::query('SELECT COUNT(*) FROM game_groups WHERE name = %s', $name)->fetchSingle();
    }

    private function deleteGroups(): void {
        DB::query('DELETE FROM game_groups WHERE name LIKE %like~', self::PREFIX);
    }
}
