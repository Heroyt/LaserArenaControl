<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Models\System;
use App\Models\SystemType;
use App\Tools\GameLoading\Evo6GameLoader;
use App\Tools\GameLoading\GameLoader;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Spiral\RoadRunner\Metrics\Metrics;
use Tests\Support\InProcessClient;

/**
 * The load request of the new game page (`assets/js/game-form`), which sends the old form's fields as JSON: the stored
 * body is what `toLoadBody()` builds (`loadBody.test.ts` fails when it no longer is). It goes through the application
 * into the loader, and the load file is read back.
 *
 * Needs the database and Redis; run with `composer test:integration`.
 */
final class NewGameLoadTest extends TestCase
{
    private const string BODY = __DIR__ . '/../Fixtures/NewGame/load-body.json';

    private string $loadDir;
    private System $system;
    /** @var array<string,object|null> Services replaced for the test */
    private array $restore = [];

    protected function setUp(): void {
        $this->loadDir = sys_get_temp_dir() . '/lac-new-game-' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->loadDir);

        $this->system = new System();
        $this->system->name = 'New game load test';
        $this->system->type = SystemType::EVO6;
        $this->system->gameLoadDir = $this->loadDir;
        self::assertTrue($this->system->save());
        System::clearQueryCache();

        // There is no RoadRunner RPC in a test run: the load and music metrics go nowhere.
        $silent = new class extends Metrics {
            public function __construct() {
            }

            public function add(string $name, float $value, array $labels = []): void {
            }

            public function set(string $name, float $value, array $labels = []): void {
            }
        };
        $container = App::getContainer();
        foreach ($container->findByType(Metrics::class) as $name) {
            $this->restore[$name] = $container->getService($name);
            $container->removeService($name);
            $container->addService($name, $silent);
        }
        // The loaders keep the metrics they were made with: make them again.
        foreach ([...$container->findByType(GameLoader::class), Evo6GameLoader::DI_NAME] as $name) {
            $container->removeService($name);
        }
    }

    protected function tearDown(): void {
        $container = App::getContainer();
        foreach ($this->restore as $name => $service) {
            $container->removeService($name);
            if ($service !== null) {
                $container->addService($name, $service);
            }
        }
        foreach ([...$container->findByType(GameLoader::class), Evo6GameLoader::DI_NAME] as $name) {
            $container->removeService($name);
        }
        $this->system->delete();
        System::clearQueryCache();
        foreach (glob($this->loadDir . '*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->loadDir);
    }

    #[Test]
    public function the_load_request_of_the_page_writes_the_load_file(): void {
        $body = file_get_contents(self::BODY);
        self::assertIsString($body);

        $response = InProcessClient::send('POST', '/api/game/load/' . $this->system->id, $body);

        $answer = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        // What the console is told to load: the seeded mode's name with the chosen variations.
        self::assertSame('1-TEAM-DEATHMACH-BM-L9', $answer['values']['mode']);
        self::assertSame('1', $answer['values']['group']);

        $file = file_get_contents($this->loadDir . '0000.game');
        self::assertIsString($file);
        preg_match_all('/^PACK\{(.*)\}#/m', $file, $packs);
        self::assertSame(
            [
                // vest, name, team, 0, VIP, 0, 0, birthday
                '1,Alpha,0,0,1,0,0,0',
                '2,Prilis Zluto,2,0,0,0,0,1',
                '3,Reg,0,0,0,0,0,0',
                '5,Del+ta.[x],2,0,0,0,0,0',
            ],
            $packs[1],
        );
        preg_match_all('/^TEAM\{(.*)\}#/m', $file, $teams);
        self::assertSame(['0,Cerveni,2', '2,Blue team,2'], $teams[1]);

        self::assertSame(1, preg_match('/GROUP\{,([^,]*),/', $file, $group));
        $meta = json_decode(
            (string) gzinflate((string) gzinflate((string) base64_decode($group[1]))),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertSame('24', $meta['music']);
        self::assertSame('1', $meta['group']);
        self::assertSame('2', $meta['table']);
        self::assertTrue($meta['resultsHidden']);
        self::assertSame(['901' => '-BM', '903' => '-L9'], $meta['variations']);
        self::assertSame('Červení', $meta['t0n']);
        self::assertSame('Příliš Žluťoučký', $meta['p2n']);
        self::assertSame('9-TST01', $meta['p3u']);
        self::assertSame([1, 2, 3, 5], $meta['vests']);
    }
}
