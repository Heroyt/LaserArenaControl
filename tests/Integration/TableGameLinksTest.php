<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Arena\Tables\Models\Table;
use App\Arena\Tables\Services\TableGameLinks;
use App\Arena\Tables\Services\TableGameLinkSync;
use App\Game\Application\UnifiedGamesSwitch;
use App\GameModels\Game\Lasermaxx\Evo6\Game as Evo6Game;
use App\Tools\ResultParsing\Evo6\ResultsParser as Evo6ResultsParser;
use Lsr\Core\App;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Mocks\NoDbGameGroup;
use Tests\Mocks\NoDbMusicMode;
use Tests\Mocks\NoDbPlayer;
use Tests\Support\Golden\GoldenFixtures;
use Tests\Support\Golden\GoldenGameModes;
use Tests\Support\Golden\NullPlayerProvider;

/**
 * `table_games` says by code what `id_table` in the legacy game tables says. Everything runs in a rolled-back
 * transaction.
 */
final class TableGameLinksTest extends TestCase
{
    private const string FIXTURE = 'evo6-0602022-fs-0115-04-t-survival-bm.game';

    protected function setUp(): void {
        DB::getConnection()->begin();
    }

    protected function tearDown(): void {
        DB::getConnection()->rollback();
        ModelRepository::clearInstances();
    }

    #[Test]
    public function a_saved_game_is_linked_to_the_table_it_is_saved_with(): void {
        [$first, $second] = [$this->table('First'), $this->table('Second')];
        $game = $this->parsedGame();

        $game->table = $first;
        self::assertTrue($game->save());
        self::assertSame($first->id, $this->linkedTable($game->code));

        $game->table = $second;
        self::assertTrue($game->save());
        self::assertSame($second->id, $this->linkedTable($game->code));

        $game->table = null;
        self::assertTrue($game->save());
        self::assertNull($this->linkedTable($game->code));
    }

    #[Test]
    public function the_installer_brings_the_links_up_to_the_legacy_column(): void {
        $table = $this->table('First');
        $game = $this->parsedGame();
        $game->table = $table;
        self::assertTrue($game->save());
        // A game stored before the links existed, and a link whose game is gone.
        DB::delete(TableGameLinks::TABLE, ['[code] = %s', $game->code]);
        DB::insert(TableGameLinks::TABLE, ['code' => 'g-deleted-game', 'id_table' => $table->id]);

        foreach (['first run', 'repeated run'] as $run) {
            (new TableGameLinks())->reconcile();

            self::assertSame($table->id, $this->linkedTable($game->code), $run);
            self::assertNull($this->linkedTable('g-deleted-game'), $run);
        }

        DB::delete(Table::TABLE, ['[id_table] = %i', $table->id]);
        self::assertNull($this->linkedTable($game->code), 'a deleted table keeps no links');
    }

    #[Test]
    public function with_the_unified_tables_the_installer_keeps_the_link_of_a_game_the_legacy_tables_do_not_have(): void {
        $table = $this->table('First');
        DB::insert(TableGameLinks::TABLE, ['code' => 'g-unified-game', 'id_table' => $table->id]);

        $container = App::getContainer();
        $switch = $container->getService('game.unifiedSwitch');
        $container->removeService('game.unifiedSwitch');
        $container->addService('game.unifiedSwitch', new UnifiedGamesSwitch(true));
        try {
            self::assertTrue(TableGameLinkSync::install());
        } finally {
            $container->removeService('game.unifiedSwitch');
            $container->addService('game.unifiedSwitch', $switch);
        }

        self::assertSame($table->id, $this->linkedTable('g-unified-game'));
    }

    private function table(string $name): Table {
        $table = new Table();
        $table->name = $name;
        self::assertTrue($table->save());

        return $table;
    }

    private function linkedTable(string $code): ?int {
        $id = DB::select(TableGameLinks::TABLE, '[id_table]')->where('[code] = %s', $code)->fetchSingle(cache: false);

        return is_numeric($id) ? (int) $id : null;
    }

    private function parsedGame(): Evo6Game {
        $contents = file_get_contents(GoldenFixtures::dir() . self::FIXTURE);
        self::assertIsString($contents);
        // The application parser and model; only the metadata lookups (music, group, user) are replaced by empty ones.
        $parser = new class (new NullPlayerProvider(), new GoldenGameModes(), Evo6Game::class) extends Evo6ResultsParser {
            public const string MUSIC_CLASS = NoDbMusicMode::class;
            public const string GAME_GROUP_CLASS = NoDbGameGroup::class;
            public const string USER_CLASS = NoDbPlayer::class;
        };
        $parser->setSource(self::FIXTURE, $contents, time());
        $game = $parser->parse();
        self::assertInstanceOf(Evo6Game::class, $game);
        // The golden game mode is not in the database: the game keeps a reference to it.
        DB::insert('game_modes', ['id_mode' => $game->mode?->id, 'name' => 'Table link test', 'type' => 'TEAM', 'systems' => '["evo6"]']);

        return $game;
    }
}
