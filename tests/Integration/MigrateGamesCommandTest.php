<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Cli\Commands\Games\MigrateGamesCommand;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\Game;
use App\Services\GameSaver;
use DateTimeImmutable;
use Lsr\Core\App;
use Lsr\Db\DB;
use Lsr\Lg\Results\AbstractResultsParser;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `games:migrate` on golden result files stored by today's import. Needs the database installed (`bin/console
 * install`) and Redis; run with `composer test:integration`. Everything runs in a rolled-back transaction.
 */
final class MigrateGamesCommandTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../Golden/games/';

    private const array GAMES = [
        'evo5' => 'evo5-0504006-0615_archive-2-solo-dubstep.game',
        'evo6' => 'evo6-0602022-fs-0115-04-t-survival-bm.game',
    ];

    private string $mapping;

    protected function setUp(): void {
        DB::getConnection()->begin();
        foreach (['evo5_games', 'evo6_games', 'games', 'game_legacy_ids'] as $table) {
            DB::delete($table, ['1 = 1']);
        }
        ModelRepository::clearInstances();
        foreach (self::GAMES as $system => $file) {
            $this->store($system, $file);
        }
        $this->mapping = (string) tempnam(sys_get_temp_dir(), 'mapping');
        file_put_contents($this->mapping, '{"byTitle": {}}');
    }

    protected function tearDown(): void {
        unlink($this->mapping);
        DB::getConnection()->rollback();
        ModelRepository::clearInstances();
        GameFactory::clearStaticCache();
    }

    #[Test]
    public function a_run_without_write_stores_nothing_and_writing_needs_the_mapping(): void {
        $dry = $this->run_([]);
        self::assertSame(Command::SUCCESS, $dry->getStatusCode(), $dry->getDisplay());
        self::assertStringContainsString('evo5 new games: read 1, inserted 1', $dry->getDisplay());

        self::assertSame(Command::INVALID, $this->run_(['--write' => true])->getStatusCode());

        self::assertSame(0, $this->count_('games'));
        self::assertSame(0, $this->count_('game_legacy_ids'));
    }

    #[Test]
    public function migrated_games_verify_and_a_repeated_run_adds_nothing(): void {
        $options = ['--write' => true, '--mode-mapping' => $this->mapping, '--batch' => '1'];
        $first = $this->run_($options);
        self::assertSame(Command::SUCCESS, $first->getStatusCode(), $first->getDisplay());
        self::assertSame(2, $this->count_('games'));
        self::assertSame($this->count_('evo5_players') + $this->count_('evo6_players'), $this->count_('game_players'));
        $hits = $this->count_('game_hits');
        self::assertSame($this->count_('evo5_hits') + $this->count_('evo6_hits'), $hits);

        $verify = $this->run_(['--verify' => true, '--mode-mapping' => $this->mapping]);
        self::assertSame(Command::SUCCESS, $verify->getStatusCode(), $verify->getDisplay());

        $again = $this->run_($options);
        self::assertStringContainsString('evo5 new games: read 0, inserted 0', $again->getDisplay());
        $refresh = $this->run_($options + ['--refresh' => true]);
        self::assertStringContainsString('evo6 refresh games: read 1, inserted 0, updated 1', $refresh->getDisplay());
        self::assertSame([2, $hits], [$this->count_('games'), $this->count_('game_hits')]);
    }

    #[Test]
    public function a_delta_run_takes_over_a_reimported_game_and_keeps_its_roster_link(): void {
        $options = ['--write' => true, '--mode-mapping' => $this->mapping];
        $this->run_($options);
        DB::insert('session_groups', ['name' => 'Migration test', 'created_at' => '2026-12-01 10:00:00']);
        DB::insert('roster_members', ['session_group_id' => DB::getInsertId(), 'name' => 'Member']);
        $member = DB::getInsertId();
        DB::query('UPDATE [game_players] SET [roster_member_id] = %i WHERE [vest] = 2', $member);
        DB::query('UPDATE [evo5_players] SET [score] = [score] + 10 WHERE [vest] = 2');
        DB::query('UPDATE [evo5_games] SET [import_time] = [import_time] + INTERVAL 1 MINUTE');

        $delta = $this->run_($options + ['--delta' => true]);

        self::assertStringContainsString('evo5 changed games: read 1, inserted 0, updated 1', $delta->getDisplay());
        self::assertStringContainsString('evo6 changed games: read 0', $delta->getDisplay());
        $player = DB::query(
            'SELECT [p.score], [p.roster_member_id] FROM [game_players] [p] JOIN [games] [g] ON [g.id] = [p.game_id]
             WHERE [g.system] = %s AND [p.vest] = 2',
            'evo5',
        )->fetch(false);
        self::assertSame([3110, $member], [(int) $player?->score, (int) $player?->roster_member_id]);
    }

    /** @param array<string, string|bool> $options */
    private function run_(array $options): CommandTester {
        $command = App::getServiceByType(MigrateGamesCommand::class);
        self::assertNotNull($command);
        $tester = new CommandTester($command);
        $tester->execute($options);

        return $tester;
    }

    private function count_(string $table): int {
        return (int) DB::query('SELECT COUNT(*) FROM %n', $table)->fetchSingle();
    }

    /** Store a golden result file as today's import does, without the meta data naming music and groups. */
    private function store(string $system, string $file): void {
        $content = preg_replace('/^(GROUP\{[^,]*,)[^,}]*/m', '$1', (string) file_get_contents(self::FIXTURES . $file));
        self::assertIsString($content);
        $parser = App::getService('result.parser.' . $system);
        self::assertInstanceOf(AbstractResultsParser::class, $parser);
        $parser->setSource($file, $content, 1_766_000_000);
        $game = $parser->parse();
        self::assertInstanceOf(Game::class, $game);
        $game->importTime = new DateTimeImmutable('2026-12-01 10:00:00');
        self::assertTrue(GameSaver::save($game));
    }
}
