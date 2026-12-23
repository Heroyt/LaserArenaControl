<?php

declare(strict_types=1);

namespace Tests\Support\Pages;

use App\Core\App;
use App\Core\Info;
use App\CQRS\Commands\ImportResultFileCommand;
use App\DataObjects\Import\ResultFileImportStatus;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\Game;
use App\GameModels\Game\GameModes\AbstractMode;
use App\Services\ResultFileImportStateRepository;
use App\Services\ResultPrintService;
use App\Services\ResultsDirectoryScanner;
use App\Services\ResultsPrecacheService;
use Lsr\Caching\Cache;
use Lsr\CQRS\CommandBus;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use Lsr\Roadrunner\Tasks\TaskProducer;
use Nette\Caching\Storage;
use Redis;
use RuntimeException;
use Throwable;

/**
 * The games the page tests render: golden result files (`tests/Golden/games/`, personal data replaced) imported the
 * way the application imports them, into an empty database made for tests.
 *
 * Game codes are random, so pages are compared with every code replaced by the game's name here.
 */
final class PageWorld
{
    /** The LaserLiga address of the world: printed with the game, and refusing every connection */
    private const string LIGA_URL = 'http://127.0.0.1:9';

    /** Stored settings the pages show, whatever the database had; put back when the world is removed */
    private const array SETTINGS = ['liga_api_url' => self::LIGA_URL, 'default_print_template' => 'graphical'];

    private const array SYSTEMS = ['evo5', 'evo6'];

    /** @var array<string, string> Game code by the game's name in this world */
    private array $codes = [];

    /** @var list<string> */
    private array $hashes = [];

    /** @var list<string> The result files' names, which the stored games carry */
    private array $files = [];

    private string $dir = '';

    /** @var array<string, string> The stored regression models before the world, by their keys */
    private array $models = [];

    /** @var array<string, mixed> Stored settings before the world, `null` for a missing one */
    private array $settings = [];

    /** @var array<string, int> Highest id of each table before the import */
    private array $lastIds = [];

    private function __construct() {
    }

    /**
     * The caller makes sure the database is one made for tests (`Tests\Support\DisposableDatabase`) and that it holds no
     * games: the lists and statistics count all of them. {@see hasGames()}
     *
     * @param array<string, string> $games Name in this world => name of a golden result file
     */
    public static function create(array $games): self {
        $world = new self();
        foreach (['game_groups' => 'id_group'] as $table => $key) {
            $world->lastIds[$table] = (int) DB::select($table, 'MAX(%n)', $key)->fetchSingle(false);
        }
        foreach (self::SETTINGS as $key => $value) {
            $world->settings[$key] = Info::get($key, useCache: false);
            Info::set($key, $value);
        }
        // The skill of a player comes from the stored regression models, which earlier games shaped: without them the
        // import computes them from the games of this world alone.
        $world->models = self::models();
        self::forget(...array_keys($world->models));
        try {
            $world->import($games);
        } catch (Throwable $e) {
            $world->destroy();
            throw $e;
        }
        return $world;
    }

    /**
     * The arena state the gate reads, as on an installation that never played: no stored rows. A stored empty value
     * takes a different number of queries than a missing one.
     */
    public static function idleArena(): void {
        self::forget(
            'gate-game',
            'gate-time',
            'gate-event',
            'evo5-game-loaded',
            'evo5-game-started',
            'evo6-game-loaded',
            'evo6-game-started',
        );
    }

    /**
     * Imports more games into the world, as they would arrive while the application runs.
     *
     * @param array<string, string> $games Name in this world => name of a golden result file
     */
    public function add(array $games): void {
        $this->import($games);
    }

    /** The variations {@see addModeVariations()} adds; fixed ids keep the pages' JSON the same from run to run */
    public const array VARIATIONS = [9001, 9002];

    /**
     * Gives a game mode two variations, the second one not offered to the public. Their values are stored in another
     * order than the one they are to be shown in.
     */
    public function addModeVariations(int $mode): void {
        [$ammo, $lives] = self::VARIATIONS;
        DB::insert('game_modes_variations', ['id_variation' => $ammo, 'name' => 'Page test ammo', 'public' => true, 'order' => 1]);
        DB::insert('game_modes_variations', ['id_variation' => $lives, 'name' => 'Page test lives', 'public' => false, 'order' => 2]);
        foreach ([[$ammo, '100', '-100B', 2], [$ammo, '50', '-50B', 1], [$lives, '3', '-3L', 1]] as [$variation, $value, $suffix, $order]) {
            DB::insert('game_modes_variations_values', [
                'id_variation' => $variation,
                'id_mode'      => $mode,
                'value'        => $value,
                'suffix'       => $suffix,
                'order'        => $order,
            ]);
        }
        self::forgetVariations();
    }

    /** What the application clears after a change of variations: their queries and the parts of pages that list modes */
    private static function forgetVariations(): void {
        $storage = App::getService('cache.storage');
        assert($storage instanceof Storage);
        $storage->clean([Cache::Tags => ['mode.variations', 'templates.mode', AbstractMode::TABLE]]);
    }

    public static function hasGames(): bool {
        foreach (self::SYSTEMS as $system) {
            if (DB::query('SELECT 1 FROM %n LIMIT 1', $system . '_games')->fetch(false) !== null) {
                return true;
            }
        }
        return false;
    }

    public function code(string $name): string {
        return $this->codes[$name] ?? throw new RuntimeException('Unknown game ' . $name);
    }

    public function game(string $name): Game {
        ModelRepository::clearInstances();
        return GameFactory::getByCode($this->code($name))
            ?? throw new RuntimeException('The game ' . $name . ' is not stored');
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed> The same data with game codes, game ids and the LaserLiga address replaced
     */
    public function anonymise(array $data): array {
        $replace = [];
        foreach ($this->codes as $name => $code) {
            $replace[$code] = '<' . $name . '>';
        }
        $replace[self::LIGA_URL] = '<liga>';
        array_walk_recursive($data, static function (mixed &$value) use ($replace): void {
            if (is_string($value)) {
                $value = strtr($value, $replace);
            }
        });
        return $data;
    }

    public function destroy(): void {
        ModelRepository::clearInstances();
        // By the file, not by the code: an import that fails after it saved its game answers without a code.
        foreach (self::SYSTEMS as $system) {
            $ids = DB::select($system . '_games', '[id_game]')->where('[results_file] IN %in', $this->files)->fetchPairs(cache: false);
            foreach ($ids as $id) {
                GameFactory::getById((int) $id, ['system' => $system])?->delete();
            }
        }
        foreach ($this->hashes as $hash) {
            DB::delete(ResultFileImportStateRepository::TABLE, ['path_hash = %s', $hash]);
        }
        DB::delete('game_groups', ['id_group > %i', $this->lastIds['game_groups'] ?? 0]);
        DB::delete('game_modes_variations_values', ['id_variation IN %in', self::VARIATIONS]);
        DB::delete('game_modes_variations', ['id_variation IN %in', self::VARIATIONS]);
        self::forgetVariations();
        foreach ($this->settings as $key => $value) {
            if ($value === null) {
                self::forget($key);
            } else {
                Info::set($key, $value);
            }
        }
        self::forget(...array_keys(self::models()));
        foreach ($this->models as $key => $value) {
            DB::insert(Info::TABLE, ['key' => $key, 'value%bin' => $value]);
        }
        self::idleArena();
        ModelRepository::clearInstances();
        if ($this->dir !== '') {
            array_map(unlink(...), glob($this->dir . '/*') ?: []);
            rmdir($this->dir);
        }
    }

    /** @return array<string, string> */
    private static function models(): array {
        /** @var array<string, string> $models */
        $models = DB::select(Info::TABLE, '[key], [value]')->where('[key] LIKE %~like~', 'Model')->fetchPairs(cache: false);
        return $models;
    }

    /** Removes stored settings, from the caches of `Info` too: they would answer with the removed value. */
    private static function forget(string ...$keys): void {
        if ($keys === []) {
            return;
        }
        DB::delete(Info::TABLE, ['[key] IN %in', $keys]);
        Info::clearStaticCache();
        $cache = App::getService('cache');
        assert($cache instanceof Cache);
        foreach ($keys as $key) {
            $cache->remove('info.' . $key);
            $cache->clean([Cache::Tags => ['info/' . $key]]);
        }
    }

    /** @param array<string, string> $games */
    private function import(array $games): void {
        $container = App::getContainer();
        $redis = App::getServiceByType(Redis::class);
        $printService = App::getServiceByType(ResultPrintService::class);
        $taskProducer = App::getServiceByType(TaskProducer::class);
        $scanner = App::getServiceByType(ResultsDirectoryScanner::class);
        $bus = App::getServiceByType(CommandBus::class);
        if ($redis === null || $printService === null || $taskProducer === null || $scanner === null || $bus === null) {
            throw new RuntimeException('A service of the import is not registered');
        }

        // There is no RoadRunner job queue in a test run: precache through the Redis list the cron mode uses.
        $precache = App::getService('resultPrecache');
        $container->removeService('resultPrecache');
        $container->addService('resultPrecache', new ResultsPrecacheService($redis, $printService, $taskProducer, 'cron'));

        if ($this->dir === '') {
            $dir = sys_get_temp_dir() . '/lac-page-world-' . uniqid('', true);
            mkdir($dir);
            $this->dir = (string) realpath($dir);
        }
        try {
            foreach ($games as $name => $fixture) {
                $this->files[] = $name;
                $file = $this->dir . '/' . $name . '.game';
                copy(ROOT . 'tests/Golden/games/' . $fixture . '.game', $file);
                $this->hashes[] = sha1($file);
                // A result file may name a music mode this database lacks; a model that was not found stays in the
                // repository, and the next game naming it would fail to save.
                ModelRepository::clearInstances();
                $queued = $scanner->scanFile($file, true)->queuedFiles[0];
                $result = $bus->dispatch(ImportResultFileCommand::fromQueuedFile($queued, force: true));
                if ($result->status !== ResultFileImportStatus::IMPORTED || $result->gameCode === null) {
                    throw new RuntimeException($fixture . ' was not imported: ' . $result->status->value . ' ' . $result->error);
                }
                $this->codes[$name] = $result->gameCode;
            }
        } finally {
            $container->removeService('resultPrecache');
            $container->addService('resultPrecache', $precache);
            ModelRepository::clearInstances();
        }
    }
}
