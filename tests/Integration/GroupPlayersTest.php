<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Game\Application\GameMigration;
use App\Game\Application\GameMigrationOptions;
use App\Models\GameGroup;
use App\Models\Group\Player;
use App\Models\Group\StoredGroupPlayers;
use App\Models\Group\Team;
use Lsr\Core\App;
use Lsr\Db\DB;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\NoLegacyModeMapping;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Pages\UsesPageWorld;

/**
 * Where the players of a group, and with them the games each has to pay, differ between the legacy and the unified
 * tables because of what the legacy data holds. Everything else is pinned by {@see GroupPagesTest}.
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:db`.
 */
final class GroupPlayersTest extends TestCase
{
    use UsesPageWorld;

    private const int GROUP = 9301;

    private static function games(): array {
        return [
            'tma'   => 'evo5-0504013-0953_archive-3-team-tma',
            'bases' => 'evo5-0504013-0957_archive-3-team-zakladny',
        ];
    }

    protected function setUp(): void {
        parent::setUp();
        $world = $this->world();
        DB::getConnection()->begin();
        DB::insert(GameGroup::TABLE, ['id_group' => self::GROUP, 'name' => 'Player test', 'active' => true]);
        DB::update('evo5_games', ['id_group' => self::GROUP], ['[code] IN %in', [$world->code('tma'), $world->code('bases')]]);
        ModelRepository::clearInstances();
    }

    protected function tearDown(): void {
        if (self::$world !== null) {
            DB::getConnection()->rollback();
            ModelRepository::clearInstances();
        }
        parent::tearDown();
    }

    /**
     * Some games have a second, empty row of a team. The legacy models key the teams of a game by colour, so the empty
     * row hides the one with the players, who then are not in the group and have nothing to pay for the game. The
     * migration leaves the empty row out.
     */
    #[Test]
    public function an_empty_second_row_of_a_team_hides_no_player_of_the_unified_tables(): void {
        $complete = $this->legacy();

        $game = DB::select('evo5_games', '[id_game]')->where('[code] = %s', $this->world()->code('tma'))->fetchSingle(false);
        $color = DB::select('evo5_teams', '[color]')->where('[id_game] = %i', $game)->orderBy('[id_team]')->fetchSingle(false);
        DB::insert('evo5_teams', ['id_game' => $game, 'color' => $color, 'score' => 0, 'position' => 1, 'name' => 'Empty']);
        ModelRepository::clearInstances();
        $hidden = $this->legacy();

        $migration = App::getServiceByType(GameMigration::class);
        self::assertNotNull($migration);
        DB::delete('games', ['1 = 1']);
        $migration->backfill($migration->source(System::Evo5), new GameMigrationOptions(new NoLegacyModeMapping(), write: true, recalculate: false));
        $reader = App::getServiceByType(StoredGroupPlayers::class);
        self::assertNotNull($reader);
        $unified = $reader->load([self::GROUP])[self::GROUP];

        self::assertLessThan(array_sum($this->played($complete)), array_sum($this->played($hidden)));
        self::assertSame($this->played($complete), $this->played($unified));
        self::assertSame($this->written($complete), $this->written($unified));
    }

    /** @return array{0:array<string,Player>,1:array<string,Team>} */
    private function legacy(): array {
        $group = GameGroup::get(self::GROUP);
        $loaded = $group->loadPlayersAndTeams($group->loadGames());
        ModelRepository::clearInstances();
        return $loaded;
    }

    /**
     * @param array{0:array<string,Player>,1:array<string,Team>} $loaded
     *
     * @return array<string,int> Games each player is to pay, by their name
     */
    private function played(array $loaded): array {
        return array_map(static fn (Player $player): int => count($player->gameCodes), $loaded[0]);
    }

    /**
     * @param array{0:array<string,Player>,1:array<string,Team>} $loaded
     *
     * @return array<array-key, mixed> As the API writes it, without the row numbers of the players
     */
    private function written(array $loaded): array {
        /** @var array<array-key, mixed> $data */
        $data = json_decode(json_encode($loaded, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        array_walk_recursive($data, static function (mixed &$value, int|string $key): void {
            if ($key === 'id' && is_int($value)) {
                $value = 0;
            }
        });
        return $data;
    }
}
