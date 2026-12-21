<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\GameModels\Game\GameModes\Deathmatch;
use App\GameModels\Game\GameModes\TeamDeathmatch;
use App\GameModels\Game\Lasermaxx\Evo5\Game as Evo5Game;
use App\GameModels\Game\Lasermaxx\Evo6\Game as Evo6Game;
use App\Tools\ResultParsing\Evo5\ResultsParser as Evo5ResultsParser;
use App\Tools\ResultParsing\Evo6\ResultsParser as Evo6ResultsParser;
use Generator;
use Lsr\Exceptions\FileException;
use Lsr\LaserLiga\PlayerProviderInterface;
use Lsr\Lg\Results\AbstractResultsParser;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\Lg\Results\Exception\ResultsParseException;
use Lsr\Lg\Results\Interface\GameModeProviderInterface;
use Lsr\Lg\Results\Interface\Models\GameInterface;
use Lsr\Lg\Results\Interface\Models\GameModeInterface;
use Nette\Utils\Strings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Mocks\NoDbGameGroup;
use Tests\Mocks\NoDbMusicMode;
use Tests\Mocks\NoDbPlayer;

/**
 * Parses the result files in `results-test/` and compares them with the expected values stored next to each
 * file in `<name>.out.json`. No database is needed: the game mode lookup is replaced by an in-memory provider.
 *
 * @phpstan-type PlayerData array{name:string,score:int,vest:int,shots:int,accuracy:int,hits:int,deaths:int,position:int,hitPlayers:array<int|string,array{count:int}>}
 * @phpstan-type TeamData array{color:int,score:int,position:int}
 * @phpstan-type GameData array{system:string,mode:array{name:string},playerCount:int,modeName:string,start:string,end:string,timing:array<string,int>,scoring:array<string,int>,players:array<int|string,PlayerData>,teams:array<int|string,TeamData>}
 */
class ResultParserTest extends TestCase
{
    #[DataProvider('getFiles')]
    public function test_parser(string $file, array $expected): void {
        $parser = $this->createParser($expected['system'], $expected['mode']['name']);
        $parser->setFile($file);

        $this->validateGame($parser->parse(), $file, $expected);
    }

    #[DataProvider('getFiles')]
    public function test_parser_from_string(string $file, array $expected): void {
        $contents = file_get_contents($file);
        $this->assertIsString($contents);

        $parser = $this->createParser($expected['system'], $expected['mode']['name']);
        $parser->setContents($contents);

        $this->validateGame($parser->parse(), $file, $expected);
    }

    #[DataProvider('getFilesError')]
    public function test_parser_error(string $file): void {
        $parser = $this->createParser('evo5');
        $parser->setFile($file);

        $this->expectException(ResultsParseException::class);
        $parser->parse();
    }

    public function test_unknown_file(): void {
        $this->expectException(FileException::class);
        $this->createParser('evo5')->setFile('');
    }

    public function test_get_glob(): void {
        foreach ([Evo5ResultsParser::getFileGlob(), Evo6ResultsParser::getFileGlob()] as $glob) {
            $files = glob(ROOT . 'results-test/' . $glob);
            $this->assertIsArray($files);
            $this->assertNotEmpty($files, 'No result file matches "' . $glob . '"');
        }
    }

    public function test_check_file_empty(): void {
        $this->assertFalse(Evo5ResultsParser::checkFile());
        $this->assertFalse(Evo6ResultsParser::checkFile());
    }

    public function test_check_file_invalid(): void {
        $this->assertFalse(Evo5ResultsParser::checkFile(ROOT . 'composer.json'));
        $this->assertFalse(Evo6ResultsParser::checkFile(ROOT . 'composer.json'));
    }

    /**
     * @return Generator<string,array{file:string,expected:GameData}>
     */
    public static function getFiles(): Generator {
        $files = glob(ROOT . 'results-test/*_archive.game');
        if ($files === false) {
            return;
        }
        foreach ($files as $file) {
            $expectedFile = str_replace('.game', '.out.json', $file);
            if ( ! file_exists($expectedFile)) {
                continue;
            }
            $contents = file_get_contents($expectedFile);
            if ($contents === false) {
                continue;
            }
            /** @var GameData $expected */
            $expected = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
            yield basename($file) => ['file' => $file, 'expected' => $expected];
        }
    }

    /**
     * @return Generator<string,array{file:string}>
     */
    public static function getFilesError(): Generator {
        $files = glob(ROOT . 'results-test/????_error.game');
        if ($files === false) {
            return;
        }
        foreach ($files as $file) {
            yield basename($file) => ['file' => $file];
        }
    }

    /**
     * @param GameData $expected
     */
    private function validateGame(GameInterface $game, string $file, array $expected): void {
        $msg = 'Value is different (file: ' . $file . ')';

        $this->assertSame($expected['system'], $game::SYSTEM, $msg);
        $this->assertSame($expected['modeName'], $game->modeName, $msg);
        $this->assertCount($expected['playerCount'], $game->players, $msg);
        $this->assertCount(count($expected['teams']), $game->teams, $msg);
        $this->assertNotNull($game->start, $msg);
        $this->assertNotNull($game->end, $msg);
        $this->assertSame(strtotime($expected['start']), $game->start->getTimestamp(), $msg);
        $this->assertSame(strtotime($expected['end']), $game->end->getTimestamp(), $msg);

        foreach ($expected['timing'] as $key => $value) {
            $this->assertEquals($value, $game->timing->{$key}, $msg . ', timing.' . $key);
        }
        foreach ($expected['scoring'] as $key => $value) {
            $this->assertEquals($value, $game->scoring->{$key}, $msg . ', scoring.' . $key);
        }

        foreach ($game->players as $player) {
            $playerData = $expected['players'][(string) $player->vest] ?? null;
            $this->assertNotNull($playerData, 'Unexpected vest ' . $player->vest . ' in ' . $file);
            $this->assertSame($playerData['name'], $player->name, $msg);
            $this->assertSame($playerData['vest'], $player->vest, $msg);
            foreach (['score', 'shots', 'accuracy', 'hits', 'deaths', 'position'] as $key) {
                $this->assertEquals(
                    $playerData[$key],
                    $player->{$key},
                    $msg . ', player ' . $player->vest . ' ' . $key,
                );
            }
            foreach ($playerData['hitPlayers'] as $target => $hit) {
                $this->assertEquals(
                    $hit['count'],
                    $player->getHitsPlayers()[$target]->count ?? 0,
                    $msg . ', player ' . $player->vest . ' hits on ' . $target,
                );
            }
        }

        foreach ($game->teams as $team) {
            $teamData = $expected['teams'][(string) $team->color] ?? null;
            $this->assertNotNull($teamData, 'Unexpected team ' . $team->color . ' in ' . $file);
            $this->assertEquals($teamData['score'], $team->score, $msg . ', team ' . $team->color . ' score');
            $this->assertEquals($teamData['position'], $team->position, $msg . ', team ' . $team->color . ' position');
        }
    }

    /**
     * @return AbstractResultsParser<*,*,*,*>
     */
    private function createParser(string $system, string $modeName = ''): AbstractResultsParser {
        $playerProvider = $this->createStub(PlayerProviderInterface::class);
        $gameModeProvider = new class ($modeName) implements GameModeProviderInterface {
            public function __construct(private readonly string $modeName) {
            }

            public function find(
                string       $name,
                GameModeType $type = GameModeType::TEAM,
                string       $system = '',
            ): ?GameModeInterface {
                // Resolve the mode class from its (database) name the same way GameModeFactory does.
                $className = str_replace(' ', '', Strings::toAscii(Strings::capitalize($this->modeName)));
                $namespaces = [
                    'App\\GameModels\\Game\\Lasermaxx\\' . ucfirst($system) . '\\GameModes\\',
                    'App\\GameModels\\Game\\Lasermaxx\\GameModes\\',
                ];
                $class = $type === GameModeType::TEAM ? TeamDeathmatch::class : Deathmatch::class;
                foreach ($namespaces as $namespace) {
                    if (class_exists($namespace . $className)) {
                        $class = $namespace . $className;
                        break;
                    }
                }
                $mode = new $class();
                $mode->name = $this->modeName;
                return $mode;
            }
        };

        // The metadata lookups (music, group, user) would hit the database: replace them with empty ones.
        return match ($system) {
            'evo6'  => new class ($playerProvider, $gameModeProvider, Evo6Game::class) extends Evo6ResultsParser {
                public const string MUSIC_CLASS = NoDbMusicMode::class;
                public const string GAME_GROUP_CLASS = NoDbGameGroup::class;
                public const string USER_CLASS = NoDbPlayer::class;
            },
            default => new class ($playerProvider, $gameModeProvider, Evo5Game::class) extends Evo5ResultsParser {
                public const string MUSIC_CLASS = NoDbMusicMode::class;
                public const string GAME_GROUP_CLASS = NoDbGameGroup::class;
                public const string USER_CLASS = NoDbPlayer::class;
            },
        };
    }
}
