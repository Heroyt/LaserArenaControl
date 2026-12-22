<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Competition\Models\Game as TournamentGame;
use App\Competition\Models\GameTeam;
use App\Competition\Models\Team as TournamentTeam;
use App\Competition\Models\Tournament;
use App\Competition\Services\TournamentProvider;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\Game as ResultGame;
use App\GameModels\Game\Lasermaxx\Evo6\Game as Evo6Game;
use App\Tools\ResultParsing\Evo6\ResultsParser as Evo6ResultsParser;
use DateTimeImmutable;
use Lsr\Core\App;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Mocks\NoDbGameGroup;
use Tests\Mocks\NoDbMusicMode;
use Tests\Mocks\NoDbPlayer;
use Tests\Support\Golden\GoldenFixtures;
use Tests\Support\Golden\GoldenGameModes;
use Tests\Support\Golden\NullPlayerProvider;

/**
 * Pairing an imported result game with a tournament game (`TournamentProvider::pairImportedGame()`): a conflicting
 * pairing is refused before anything is written.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`.
 * The tournament and the imported game this test creates are removed again.
 */
final class PairImportedGameTest extends TestCase
{
    private const string FIXTURE = 'evo6-0602022-fs-0115-04-t-survival-bm.game';

    private Tournament $tournament;
    private TournamentGame $targetGame;
    /** @var list<GameTeam> */
    private array $slots = [];
    private ResultGame $sourceGame;
    private TournamentProvider $provider;
    private ?int $modeId = null;

    protected function setUp(): void {
        $this->provider = App::getContainer()->getByType(TournamentProvider::class);

        $tournament = new Tournament();
        $tournament->name = 'Pairing test';
        $tournament->start = new DateTimeImmutable('+1 day');
        $tournament->save();
        $this->tournament = $tournament;

        $game = new TournamentGame();
        $game->tournament = $tournament;
        $game->start = new DateTimeImmutable('+1 day');
        $game->save();
        $this->targetGame = $game;

        foreach ([0, 1] as $key) {
            $team = new TournamentTeam();
            $team->tournament = $tournament;
            $team->name = 'Team ' . $key;
            $team->save();

            DB::insert(GameTeam::TABLE, ['id_game' => $game->id, 'key' => $key, 'id_team' => $team->id]);
        }
        // The game was loaded before its slots were inserted.
        ModelRepository::clearInstances();
        $this->slots = array_values(GameTeam::query()->where("id_game = %i", $game->id)->orderBy("[key]")->get());

        $this->sourceGame = $this->importSourceGame();
    }

    protected function tearDown(): void {
        if (isset($this->sourceGame)) {
            $this->sourceGame->delete();
        }
        if ($this->modeId !== null) {
            DB::delete('game_modes', ['id_mode = %i', $this->modeId]);
        }
        DB::delete(Tournament::TABLE, ['id_tournament = %i', $this->tournament->id]);
    }

    #[Test]
    public function two_imported_teams_on_one_slot_are_refused_and_nothing_is_written(): void {
        [$first, $second] = $this->sourceTeamIds();

        try {
            $this->provider->pairImportedGame(
                $this->tournament,
                $this->sourceGame->code,
                $this->targetGame->id,
                [$first => $this->slots[0]->id, $second => $this->slots[0]->id],
                [],
                [],
                [],
            );
            self::fail('Two teams on one slot must be refused.');
        } catch (RuntimeException) {
        }

        $this->assertNothingWritten();
    }

    #[Test]
    public function a_slot_that_already_holds_a_result_is_refused_without_the_overwrite(): void {
        [$first, $second] = $this->sourceTeamIds();
        DB::update(GameTeam::TABLE, ['score' => 1234], ['id_game = %i AND [key] = %i', $this->targetGame->id, 0]);
        ModelRepository::clearInstances(); // The slots were loaded before the update.

        try {
            $this->provider->pairImportedGame(
                $this->tournament,
                $this->sourceGame->code,
                $this->targetGame->id,
                [$first => $this->slots[0]->id, $second => $this->slots[1]->id],
                [],
                [],
                [],
            );
            self::fail('A filled slot must not be overwritten.');
        } catch (RuntimeException) {
        }

        self::assertSame(
            1234,
            (int) DB::select(GameTeam::TABLE, 'score')->where('id_game = %i AND [key] = 0', $this->targetGame->id)->fetchSingle(false),
        );
        self::assertNull(DB::select(GameTeam::TABLE, 'score')->where('id_game = %i AND [key] = 1', $this->targetGame->id)->fetchSingle(false));
    }

    #[Test]
    public function distinct_slots_are_paired_and_get_the_imported_result(): void {
        [$first, $second] = $this->sourceTeamIds();

        $result = $this->provider->pairImportedGame(
            $this->tournament,
            $this->sourceGame->code,
            $this->targetGame->id,
            [$first => $this->slots[0]->id, $second => $this->slots[1]->id],
            [$first => 500, $second => 400],
            [$first => 1, $second => 2],
            [],
        );

        self::assertSame(2, $result['teams']);
        $scores = DB::select(GameTeam::TABLE, '[key], score')
            ->where('id_game = %i', $this->targetGame->id)
            ->orderBy('[key]')
            ->fetchPairs('key', 'score');
        self::assertSame([0 => 500, 1 => 400], array_map('intval', $scores));
    }

    private function assertNothingWritten(): void {
        $filled = DB::select(GameTeam::TABLE, 'COUNT(*)')
            ->where('id_game = %i AND (score IS NOT NULL OR position IS NOT NULL OR points IS NOT NULL)', $this->targetGame->id)
            ->fetchSingle(false);
        self::assertSame(0, (int) $filled, 'A refused pairing wrote a slot.');
        $paired = DB::select(TournamentGame::TABLE, 'code')->where('id_game = %i', $this->targetGame->id)->fetchSingle(false);
        self::assertNull($paired);
    }

    /** @return array{int,int} */
    private function sourceTeamIds(): array {
        $ids = array_map(static fn ($team) => $team->id, iterator_to_array($this->sourceGame->teams, false));
        self::assertGreaterThanOrEqual(2, count($ids));
        return [$ids[0], $ids[1]];
    }

    private function importSourceGame(): ResultGame {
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
        $this->modeId = $game->mode->id;
        DB::insert('game_modes', ['id_mode' => $this->modeId, 'name' => 'Pairing test', 'type' => 'TEAM', 'systems' => '["evo6"]']);
        self::assertTrue($game->save());

        $loaded = GameFactory::getByCode($game->code);
        self::assertNotNull($loaded);
        return $loaded;
    }
}
