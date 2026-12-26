<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\Controllers\Api\Logs;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Request;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use ReflectionProperty;

final class LogsControllerTest extends TestCase
{
    private const string DATE = '2027-01-01';
    private const string LINE = "[2027-01-01 08:00:00] INFO: A listed line\n";
    private const string DIR = LOG_DIR . 'logs-test/';

    protected function setUp(): void {
        parent::setUp();
        if ( ! is_dir(self::DIR)) {
            mkdir(self::DIR, 0777, true);
        }
        file_put_contents(self::DIR . 'listed-' . self::DATE . '.log', self::LINE);
    }

    protected function tearDown(): void {
        unlink(self::DIR . 'listed-' . self::DATE . '.log');
        rmdir(self::DIR);
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function listed(): iterable {
        yield 'a name and its date' => [['log' => 'logs-test/listed', 'date' => self::DATE]];
        yield 'the whole name' => [['log' => 'logs-test/listed-' . self::DATE]];
    }

    /**
     * @param  array<string, string>  $query
     */
    #[Test]
    #[DataProvider('listed')]
    public function a_listed_log_is_shown(array $query): void {
        $response = $this->call('show', $query);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('A listed line', (string) $response->getBody());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, int}>
     */
    public static function refused(): iterable {
        foreach (['show', 'download'] as $action) {
            yield $action . ': no such log' => [$action, ['log' => 'logs-test/other', 'date' => self::DATE], 404];
            yield $action . ': another spelling of a listed name' => [
                $action,
                ['log' => 'logs-test/../logs-test/listed', 'date' => self::DATE],
                404,
            ];
            yield $action . ': not a date' => [$action, ['log' => 'logs-test/listed', 'date' => 'yesterday'], 400];
            yield $action . ': not a name' => [$action, ['log' => ['logs-test/listed'], 'date' => self::DATE], 400];
        }
    }

    /**
     * @param  array<string, mixed>  $query
     */
    #[Test]
    #[DataProvider('refused')]
    public function only_the_listed_logs_are_offered(string $action, array $query, int $status): void {
        $response = $this->call($action, $query);

        self::assertSame($status, $response->getStatusCode());
        self::assertStringNotContainsString('A listed line', (string) $response->getBody());
    }

    /**
     * @param  'show'|'download'|string  $action
     * @param  array<string, mixed>  $query
     */
    private function call(string $action, array $query): ResponseInterface {
        $request = new Request((new ServerRequest('GET', 'http://lac/api/logs'))->withQueryParams($query));
        $logs = new Logs();
        // Not init(): it starts the session in Redis, which unit tests do not have
        new ReflectionProperty(Controller::class, 'request')->setValue($logs, $request);
        return $logs->{$action}($request);
    }
}
