<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\CQRS\CommandHandlers\ClearGroupsCommandHandler;
use App\CQRS\Commands\ClearGroupsCommand;
use App\Game\Application\GameMigration;
use App\Game\Application\GameMigrationOptions;
use App\Game\Application\Query\GameIndex;
use App\Game\Application\UnifiedGamesSwitch;
use App\Models\GameGroup;
use DateTimeImmutable;
use Dibi\Event;
use Lsr\Core\App;
use Lsr\Db\DB;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\NoLegacyModeMapping;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Pages\UsesPageWorld;

/**
 * Which groups the hourly clean-up deletes and hides, by their finished games: the same with the legacy tables and
 * with the unified ones.
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:db`.
 */
final class ClearGroupsTest extends TestCase
{
    use UsesPageWorld;

    private const int WITHOUT_GAMES = 9201;
    private const int JUST_MADE = 9202;
    private const int PLAYED_LONG_AGO = 9203;
    private const int PLAYED_JUST_NOW = 9204;
    private const int UNFINISHED_ONLY = 9205;
    private const int CLOSED = 9206;

    private static function games(): array {
        return [
            'tma'        => 'evo5-0504013-0953_archive-3-team-tma',
            'survival'   => 'evo5-0504013-0954_archive-3-solo-survival',
            'bases'      => 'evo5-0504013-0957_archive-3-team-zakladny',
            'unfinished' => 'evo5-0504011-0026_archive-3-team-csgo',
            'evo6'       => 'evo6-0602022-fs-0589-01-t-dm-13-bm',
        ];
    }

    protected function setUp(): void {
        parent::setUp();
        $this->world();
        DB::getConnection()->begin();
        $this->arrange();
    }

    protected function tearDown(): void {
        if (self::$world !== null) {
            DB::getConnection()->rollback();
            ModelRepository::clearInstances();
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{bool}> */
    public static function tables(): iterable {
        yield 'legacy tables' => [false];
        yield 'unified tables' => [true];
    }

    #[DataProvider('tables')]
    #[Test]
    public function groups_without_finished_games_are_deleted_and_those_played_long_ago_are_hidden(bool $unified): void {
        if ($unified) {
            $this->migrate();
        }
        $index = App::getServiceByType(GameIndex::class);
        self::assertNotNull($index);
        $handler = new ClearGroupsCommandHandler(new UnifiedGamesSwitch($unified), $index);

        $reads = 0;
        DB::getConnection()->connection->onEvent[] = static function (Event $event) use (&$reads): void {
            if (($event->type & Event::QUERY) !== 0 && str_contains($event->sql, 'FROM `games` ')) {
                $reads++;
            }
        };
        $response = $handler->handle(new ClearGroupsCommand());

        self::assertSame(2, $response->deleted);
        // A deleted group is counted as hidden too: it has no game younger than two days either
        self::assertSame(3, $response->hidden);
        self::assertEquals(
            [
                self::JUST_MADE       => 1,
                self::PLAYED_LONG_AGO => 0,
                self::PLAYED_JUST_NOW => 1,
                self::CLOSED          => 0,
            ],
            DB::select(GameGroup::TABLE, '[id_group], [active]')->orderBy('[id_group]')->fetchPairs(cache: false),
        );
        // One read for all the groups
        self::assertSame($unified ? 1 : 0, $reads);
    }

    private function arrange(): void {
        $world = $this->world();
        foreach (['evo5_games', 'evo6_games'] as $table) {
            DB::update($table, ['id_group' => null], ['1 = 1']);
        }
        DB::delete(GameGroup::TABLE, ['1 = 1']);
        $yesterday = new DateTimeImmutable('-1 day');
        foreach ([
            self::WITHOUT_GAMES   => [true, $yesterday],
            self::JUST_MADE       => [true, new DateTimeImmutable()],
            self::PLAYED_LONG_AGO => [true, $yesterday],
            self::PLAYED_JUST_NOW => [true, $yesterday],
            self::UNFINISHED_ONLY => [true, $yesterday],
            self::CLOSED          => [false, $yesterday],
        ] as $id => [$active, $created]) {
            DB::insert(GameGroup::TABLE, ['id_group' => $id, 'name' => 'Clear test', 'active' => $active, 'created_at' => $created]);
        }

        DB::update('evo5_games', ['id_group' => self::PLAYED_LONG_AGO], ['code = %s', $world->code('tma')]);
        DB::update('evo6_games', ['id_group' => self::PLAYED_LONG_AGO], ['code = %s', $world->code('evo6')]);
        // Of the two games of this group only the older one of the other system is old
        DB::update('evo5_games', ['id_group' => self::PLAYED_JUST_NOW], ['code = %s', $world->code('survival')]);
        DB::update(
            'evo5_games',
            ['id_group' => self::PLAYED_JUST_NOW, 'start' => new DateTimeImmutable('-1 hour'), 'end' => new DateTimeImmutable('-45 minutes')],
            ['code = %s', $world->code('bases')],
        );
        DB::update('evo5_games', ['id_group' => self::UNFINISHED_ONLY, 'end' => null], ['code = %s', $world->code('unfinished')]);
        ModelRepository::clearInstances();
    }

    private function migrate(): void {
        DB::delete('games', ['1 = 1']);
        $migration = App::getServiceByType(GameMigration::class);
        self::assertNotNull($migration);
        $options = new GameMigrationOptions(new NoLegacyModeMapping(), write: true, recalculate: false);
        foreach ([System::Evo5, System::Evo6] as $system) {
            $migration->backfill($migration->source($system), $options);
            // Without the legacy games the handler cannot pass by reading them
            DB::delete($system->value . '_games', ['1 = 1']);
        }
    }
}
