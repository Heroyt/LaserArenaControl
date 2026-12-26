<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\App;
use App\Core\Logging\CredentialMask;
use App\Services\GuzzleFactory;
use Lsr\Logging\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tracy\Debugger;

final class CredentialMaskTest extends TestCase
{
    private const string KEY = 'k3yAbCdEfGhIjKlMnOpQrStUvWxYz0123456789';

    #[Test]
    public function a_request_leaves_no_credential_in_the_request_log(): void {
        $log = LOG_DIR . 'guzzle-' . date('Y-m-d') . '.log';
        $written = $this->appendedTo($log, function (): void {
            $socket = stream_socket_server('tcp://127.0.0.1:0');
            self::assertIsResource($socket);
            $address = (string) stream_socket_get_name($socket, false);
            fclose($socket);
            $server = proc_open(
                [PHP_BINARY, '-S', $address, ROOT . 'tests/Fixtures/refusing-api.php'],
                [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
            );
            self::assertIsResource($server);

            try {
                for ($i = 0; $i < 250 && ! ($connection = @stream_socket_client('tcp://' . $address)); $i++) {
                    usleep(20_000);
                }
                self::assertNotFalse($connection, 'The test server did not start.');
                fclose($connection);

                $response = new GuzzleFactory()->makeClient('http://' . $address, self::KEY)->post(
                    'players?api_key=' . self::KEY,
                    [
                        'headers' => ['Cookie' => 'session=' . self::KEY],
                        'json'    => ['password' => 'correct horse', 'token' => self::KEY],
                    ],
                );
                self::assertSame(403, $response->getStatusCode());
            } finally {
                proc_terminate($server);
                proc_close($server);
            }
        });

        // Not even a longer start of the key than the four characters that tell keys apart
        self::assertStringNotContainsString(substr(self::KEY, 0, 5), $written);
        self::assertStringNotContainsString('correct horse', $written);
        self::assertStringContainsString('Authorization: Bearer k3yA***', $written);
        self::assertStringContainsString('api_key=k3yA***', $written);
        self::assertStringContainsString('Cookie: session=k3yA***', $written);
        self::assertStringContainsString('Set-Cookie: session=k3yA***; Path=/', $written);
        // The body of the answer
        self::assertStringContainsString('"received":{"token":"k3yA***"}', $written);
    }

    #[Test]
    public function the_loggers_of_the_container_mask_too(): void {
        $logger = App::getContainer()->getService('db.logger');
        assert($logger instanceof Logger);

        $written = $this->appendedTo(
            LOG_DIR . 'db-' . date('Y-m-d') . '.log',
            static fn () => $logger->debug(
                'SQL: REPLACE INTO `system_info` (`key`, `value`) VALUES (\'liga_api_key\', \'\0\0\0\2' . self::KEY . '\')',
            ),
        );

        self::assertStringContainsString('liga_api_key', $written);
        self::assertStringNotContainsString(substr(self::KEY, 0, 5), $written);
    }

    #[Test]
    public function an_error_report_hides_credentials(): void {
        $report = TMP_DIR . 'error-report-' . bin2hex(random_bytes(8)) . '.html';
        $_SERVER['HTTP_X_DEVICE_TOKEN'] = self::KEY;
        $_SERVER['LIGA_API_KEY'] = self::KEY;
        $_SERVER['FORWARDED_HEADER'] = 'Bearer ' . self::KEY;
        try {
            Debugger::getBlueScreen()->renderToFile(new RuntimeException('Probe'), $report);
            $html = (string) file_get_contents($report);
        } finally {
            unset($_SERVER['HTTP_X_DEVICE_TOKEN'], $_SERVER['LIGA_API_KEY'], $_SERVER['FORWARDED_HEADER']);
            @unlink($report);
        }

        self::assertStringContainsString('HTTP_X_DEVICE_TOKEN', $html);
        self::assertStringNotContainsString(substr(self::KEY, 0, 8), $html);
    }

    /**
     * @return iterable<string, array{string, string}> A line and what of it is written
     */
    public static function lines(): iterable {
        yield 'headers of a message' => [
            "Authorization: Bearer abcdefgh\r\nX-Device-Token: ijklmnop\r\nHost: liga",
            "Authorization: Bearer abcd***\r\nX-Device-Token: ijkl***\r\nHost: liga",
        ];
        yield 'every cookie' => ['Cookie: a=abcdefgh; b=xy', 'Cookie: a=abcd***; b=***'];
        yield 'a dumped header' => ['{"Authorization":["Bearer abcdefgh"]}', '{"Authorization":["Bearer abcd***"]}'];
        yield 'a query' => ['GET /x?access_token=abcdefgh&key=ijklmnop&page=2', 'GET /x?access_token=abcd***&key=ijkl***&page=2'];
        yield 'a form body, a password whole' => ['name=Eve&password=hunter22', 'name=Eve&password=***'];
        yield 'JSON inside JSON' => [
            '{"response":"{\"values\":{\"token\":\"abcdefgh\"}}"}',
            '{"response":"{\"values\":{\"token\":\"abcd***\"}}"}',
        ];
        yield 'a cut body' => ['{"data":{"token":"abcdefg', '{"data":{"token":"abcd***'];
        yield 'credentials in a URL' => ['http://arena:abcdefgh@host/api', 'http://arena:***@host/api'];
        yield 'a password with a quote' => ['{"password":"ab\"cdefgh","name":"Eve"}', '{"password":"***","name":"Eve"}'];
        yield 'a key with a quote keeps its start' => ['{"token":"abcd\"efgh"}', '{"token":"abcd***"}'];
        yield 'a value that ends in a backslash' => ['{"password":"abcdefgh\\\\","name":"Eve"}', '{"password":"***\\\\","name":"Eve"}'];
        foreach ([2, 3] as $depth) {
            yield 'a quote and a final backslash, JSON ' . $depth . ' deep' => [
                self::json(['password' => 'ab"cdefgh\\', 'name' => 'Eve'], $depth),
                self::json(['password' => '***\\', 'name' => 'Eve'], $depth),
            ];
        }
        yield 'a password in the middle of a line' => ['Refused: password=hunter22 user=eve', 'Refused: password=*** user=eve'];
        yield 'a quoted password' => ["host=db password='hunter 22';", "host=db password='***';"];
        yield 'header lists' => [
            '{"X-Device-Token":["abcdefgh"],"Cookie":["a=abcdefgh; b=xy"],"Set-Cookie":["sid=abcdefgh; Path=/","t=ijklmnop"],'
            . '"Authorization":["Basic abcdefgh"],"Host":["liga"]}',
            '{"X-Device-Token":["abcd***"],"Cookie":["a=abcd***; b=***"],"Set-Cookie":["sid=abcd***; Path=/","t=ijkl***"],'
            . '"Authorization":["Basic abcd***"],"Host":["liga"]}',
        ];
        yield 'a list with an empty string' => ['{"token":["","abcdefgh"],"page":2}', '{"token":["","abcd***"],"page":2}'];
        yield 'nothing to hide' => [
            'GET /api/players?arena=self&limit=20 {"key":3,"token":null,"name":"Eve"}',
            'GET /api/players?arena=self&limit=20 {"key":3,"token":null,"name":"Eve"}',
        ];
    }

    #[Test]
    #[DataProvider('lines')]
    public function credentials_are_masked(string $line, string $written): void {
        self::assertSame($written, CredentialMask::mask($line));
        // A line that is masked already stays as it is
        self::assertSame($written, CredentialMask::mask($written));
    }

    /**
     * JSON that holds JSON as a string, `$depth` levels of it.
     *
     * @param  array<string, string>  $data
     */
    private static function json(array $data, int $depth): string {
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        for ($i = 1; $i < $depth; $i++) {
            $json = json_encode(['body' => $json], JSON_THROW_ON_ERROR);
        }
        return $json;
    }

    /**
     * What `$write` added to a log file.
     */
    private function appendedTo(string $file, callable $write): string {
        clearstatcache();
        $before = is_file($file) ? (int) filesize($file) : 0;
        $write();
        return (string) file_get_contents($file, offset: $before);
    }
}
