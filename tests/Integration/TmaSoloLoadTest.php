<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Models\System;
use App\Models\SystemType;
use App\Tools\GameLoading\Evo5GameLoader;
use App\Tools\GameLoading\Evo6GameLoader;
use App\Tools\GameLoading\LasermaxxGameLoader;
use Generator;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Which team a load file puts the players of a game in (D-102): only T.M.A. solo forces the red team (team 0, and the
 * solo team of the file), team T.M.A. and the other solo modes keep their teams.
 *
 * Loads games with the game modes the installation seeds (`bin/console install`) and reads back the load file. Needs
 * the database and Redis; run with `composer test:integration`.
 */
final class TmaSoloLoadTest extends TestCase
{
    private string $loadDir;

    /** @var array<string,mixed> The metadata of the last load */
    private array $meta = [];

    protected function setUp(): void {
        $this->loadDir = sys_get_temp_dir() . '/lac-tma-solo-' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->loadDir);
    }

    protected function tearDown(): void {
        foreach (glob($this->loadDir . '*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->loadDir);
    }

    /**
     * @return Generator<string, array{string}>
     */
    public static function provideSystems(): Generator {
        yield 'EVO-6' => [Evo6GameLoader::DI_NAME];
        yield 'EVO-5' => [Evo5GameLoader::DI_NAME];
    }

    #[Test]
    #[DataProvider('provideSystems')]
    public function tma_solo_loads_every_player_into_the_red_team(string $loaderName): void {
        $file = $this->load($loaderName, '3-SOLO-TMA', [
            1 => ['name' => 'Anna'],
            2 => ['name' => 'Bob'],
            3 => ['name' => 'Cyril', 'team' => '2'],
        ]);

        self::assertSame(['0', '0', '0'], self::playerTeams($file));
        if ($loaderName === Evo6GameLoader::DI_NAME) {
            self::assertSame('0', self::soloTeam($file));
        }
    }

    #[Test]
    #[DataProvider('provideSystems')]
    public function other_solo_modes_keep_the_solo_team_two(string $loaderName): void {
        $file = $this->load($loaderName, '2-SOLO-DEATHMACH', [
            1 => ['name' => 'Anna'],
            2 => ['name' => 'Bob'],
        ]);

        self::assertSame(['2', '2'], self::playerTeams($file));
        if ($loaderName === Evo6GameLoader::DI_NAME) {
            self::assertSame('2', self::soloTeam($file));
        }
    }

    #[Test]
    #[DataProvider('provideSystems')]
    public function team_tma_assigns_the_colours_as_usual(string $loaderName): void {
        $file = $this->load(
            $loaderName,
            '3-TEAM-TMA',
            [
                1 => ['name' => 'Anna', 'team' => '1'],
                2 => ['name' => 'Bob', 'team' => '2'],
                3 => ['name' => 'Cyril', 'team' => '1'],
            ],
            [1 => ['name' => 'Green'], 2 => ['name' => 'Blue']],
        );

        self::assertSame(['1', '2', '1'], self::playerTeams($file));
        if ($loaderName === Evo6GameLoader::DI_NAME) {
            self::assertSame('2', self::soloTeam($file));
        }
    }

    /** The console selects a style only by its exact name; the result parser hashes the name in lower case. */
    #[Test]
    #[DataProvider('provideSystems')]
    public function keeps_the_configured_spelling_of_the_style(string $loaderName): void {
        $this->load($loaderName, '3-TEAM-TMA', [
            2 => ['name' => 'Bob', 'team' => '1'],
            1 => ['name' => 'Anna', 'team' => '0'],
        ]);

        self::assertSame('3-TEAM-TMA', $this->meta['mode']);
        self::assertSame(md5('3-team-tma;1-Anna;2-Bob'), $this->meta['hash']);
    }

    /**
     * @param  array<int, array{name:string, team?:string}>  $players
     * @param  array<int, array{name:string}>  $teams
     * @return string The load file
     */
    private function load(string $loaderName, string $loadName, array $players, array $teams = []): string {
        $loader = App::getService($loaderName);
        assert($loader instanceof LasermaxxGameLoader);

        $system = new System();
        $system->name = $loaderName;
        $system->type = $loaderName === Evo6GameLoader::DI_NAME ? SystemType::EVO6 : SystemType::EVO5;
        $system->gameLoadDir = $this->loadDir;
        $loader->system = $system;

        $modeId = DB::getConnection()->query('SELECT id_mode FROM game_modes WHERE load_name = %s', $loadName)
            ->fetchSingle();
        self::assertNotFalse($modeId, 'The installation seeds the game mode ' . $loadName);

        $this->meta = $loader->loadGame([
            'game-mode' => (string) $modeId,
            'player'    => array_map(static fn (array $player) => $player + ['code' => ''], $players),
            'team'      => $teams,
        ]);

        $content = file_get_contents($this->loadDir . '0000.game');
        self::assertIsString($content);
        return $content;
    }

    /**
     * @return list<string>
     */
    private static function playerTeams(string $file): array {
        preg_match_all('/PACK\{\d+,[^,]*,(\d+),/', $file, $matches);
        return $matches[1];
    }

    private static function soloTeam(string $file): string {
        self::assertSame(1, preg_match('/GROUP\{,[^,]*,(\d+)}/', $file, $matches));
        return $matches[1];
    }
}
