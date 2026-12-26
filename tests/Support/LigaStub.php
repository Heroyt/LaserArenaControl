<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Competition\Services\TournamentProvider;
use App\Core\App;
use App\Services\GuzzleFactory;
use App\Services\LaserLiga\LigaApi;
use App\Services\LaserLiga\Outbox\OutboxDelivery;
use App\Services\LaserLiga\PlayerProvider;
use App\Services\LaserLiga\StoredGameSender;
use RuntimeException;
use Spiral\RoadRunner\Metrics\Metrics;
use Symfony\Component\Serializer\Serializer;

use function assert;

/**
 * A LaserLiga of the test's own: PHP's web server on a local port, which records every request and answers what the test
 * says. The application's LaserLiga client is one that points at it, with metrics that go nowhere, until {@see stop()}.
 */
final class LigaStub
{
    /** Services that keep the client they were built with */
    private const array CLIENTS_OF_THE_API = [OutboxDelivery::class, StoredGameSender::class, TournamentProvider::class, PlayerProvider::class];

    public LigaApi $api;

    /** @param resource $process */
    private function __construct(
        private readonly string  $dir,
        private $process,
        private readonly LigaApi $previous,
    ) {
    }

    public static function start(Metrics $metrics): self {
        $dir = sys_get_temp_dir() . '/lac-liga-stub-' . uniqid('', true);
        mkdir($dir);
        file_put_contents($dir . '/router.php', <<<'PHP'
            <?php
            $dir = __DIR__;
            $path = $_SERVER['REQUEST_URI'];
            file_put_contents($dir . '/requests', json_encode([$_SERVER['REQUEST_METHOD'], $path, file_get_contents('php://input')]) . "\n", FILE_APPEND);
            $state = json_decode((string) @file_get_contents($dir . '/state.json'), true) ?? [];
            header('Content-Type: application/json');
            if (preg_match('~games/([^/]+)/users$~', $path, $match) === 1) {
                echo json_encode((object) ($state['users'][$match[1]] ?? []));
                return true;
            }
            // LaserLiga knows no player here, such as one a result file names by code
            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                http_response_code(404);
                return true;
            }
            // Tournament standings are not accepted: the tests record only that they were sent
            http_response_code(str_contains($path, '/api/tournament/') ? 503 : $state['status'] ?? 200);
            echo '{}';
            return true;
            PHP);

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new RuntimeException('No free port');
        }
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $process = proc_open([PHP_BINARY, '-S', $address, $dir . '/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if ($process === false) {
            throw new RuntimeException('The stub did not start');
        }
        $port = (int) substr($address, (int) strrpos($address, ':') + 1);
        for ($i = 0; $i < 500; $i++) {
            $connection = @fsockopen('127.0.0.1', $port);
            if ($connection !== false) {
                fclose($connection);
                break;
            }
            usleep(10_000);
        }

        $serializer = App::getService('symfony.serializer');
        $guzzle = App::getServiceByType(GuzzleFactory::class);
        $previous = App::getService('liga');
        assert($serializer instanceof Serializer && $guzzle !== null && $previous instanceof LigaApi);
        $stub = new self($dir, $process, $previous);
        $stub->api = new LigaApi('http://' . $address . '/', 'stub-key', $metrics, $serializer, $guzzle);
        self::install($stub->api);

        return $stub;
    }

    /**
     * The accounts `games/<code>/users` answers with, by vest.
     *
     * @param array<string,array<int,array<string,mixed>>> $users By game code
     */
    public function users(array $users): void {
        $this->state('users', $users);
    }

    /** The status of every other answer. */
    public function status(int $status): void {
        $this->state('status', $status);
    }

    /**
     * @return list<array{0:string,1:string,2:string}> Method, path and body of every request since the last call
     */
    public function requests(): array {
        $file = $this->dir . '/requests';
        if ( ! is_file($file)) {
            return [];
        }
        $lines = array_filter(explode("\n", (string) file_get_contents($file)));
        unlink($file);

        return array_values(array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines));
    }

    public function stop(): void {
        self::install($this->previous);
        proc_terminate($this->process);
        proc_close($this->process);
        array_map(unlink(...), glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    private static function install(LigaApi $api): void {
        $container = App::getContainer();
        $container->removeService('liga');
        $container->addService('liga', $api);
        LigaApi::$instance = $api;
        foreach (self::CLIENTS_OF_THE_API as $class) {
            foreach ($container->findByType($class) as $name) {
                $container->removeService($name);
            }
        }
    }

    private function state(string $key, mixed $value): void {
        $file = $this->dir . '/state.json';
        $state = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        $state[$key] = $value;
        file_put_contents($file, json_encode($state));
    }
}
