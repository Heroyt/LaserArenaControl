<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\Live\LiveRules;
use App\Agent\Live\LiveScores;
use App\Agent\Live\ResultFileLiveRules;
use App\GameModels\Game\Lasermaxx\Evo6\Game;
use App\Tools\GameLoading\LasermaxxLoadData;
use Generator;
use Lsr\Lg\Results\LaserMaxx\Evo6\ResultsParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Agent\FixedLiveSystemDirectory;
use Tests\Support\Golden\GoldenFixtures;
use Tests\Support\Golden\GoldenGameModes;
use Tests\Support\Golden\ParserFactory;

/**
 * The rules read from the console's result file, checked against the scores the console itself wrote into the golden
 * games: with every hit known, the live score is the console's score without the parts no hit gives.
 */
final class LiveRulesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void {
        parent::setUp();
        GoldenFixtures::useApplicationContainer();
        $this->dir = sys_get_temp_dir() . '/lac-live-rules-' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->dir);
    }

    protected function tearDown(): void {
        array_map(unlink(...), glob($this->dir . '*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    /**
     * @return Generator<string, array{string, string|null}>
     */
    public static function games(): Generator {
        GoldenFixtures::warmUp();
        yield 'solo' => ['evo6-0602022-fs-0174-02-s-dm-bm.game', null];
        yield 'csgo' => ['evo6-0602022-0064-06-csgo.game', null];
        yield 'team deathmatch' => ['evo6-0602022-fs-0126-01-t-dm-13-bm.game', null];
        yield 'survival' => ['evo6-0602022-fs-0115-04-t-survival-bm.game', null];
        yield 'shots cost points' => ['evo6-0602022-0009-new-team-play.game', LiveRules::UNSUPPORTED_SHOTS];
        yield 'rock, paper, scissors' => ['evo6-0602022-fs-0045-09-knp-10-bm.game', LiveRules::UNSUPPORTED_STYLE];
    }

    #[Test]
    #[DataProvider('games')]
    public function the_live_score_of_every_hit_is_the_score_of_the_console(string $fixture, ?string $unsupported): void {
        $path = GoldenFixtures::dir() . $fixture;
        $game = $this->parser()->setFile($path)->parse();
        self::assertInstanceOf(Game::class, $game);

        $rules = LiveRules::fromContents((string) file_get_contents($path));

        self::assertNotNull($rules);
        self::assertSame($unsupported, $rules->unsupported);
        if ($unsupported !== null) {
            return;
        }
        $matrix = [];
        $expected = [];
        foreach ($game->players as $player) {
            foreach ($player->hitPlayers as $hit) {
                if ($hit->count > 0) {
                    $matrix[$player->vest][$hit->playerTarget->vest] = $hit->count;
                }
            }
            $expected[$player->vest] = $player->score - $player->shotPoints - $player->scorePowers - $player->scoreMines
                - $player->scoreAccuracy - $player->scoreVip - $player->scoreActivity - $player->scoreEncouragement
                - $player->scoreKnockout - $player->scorePenalty - $player->scoreReality - $player->scoreBonus;
        }

        $scores = LiveScores::scores($rules, $matrix);

        ksort($expected);
        self::assertNotNull($scores);
        ksort($scores['players']);
        self::assertSame($expected, $scores['players']);
    }

    #[Test]
    public function the_file_of_a_game_that_started_long_before_the_feeds_game_is_not_its_rules(): void {
        copy(GoldenFixtures::dir() . 'evo6-0602022-0064-06-csgo.game', $this->dir . '0064.game');
        $source = new ResultFileLiveRules(new FixedLiveSystemDirectory([1 => 'evo6'], [1 => $this->dir]));
        $game = $this->parser()->setFile($this->dir . '0064.game')->parse();
        self::assertNotNull($game->start);

        self::assertNotNull($source->rulesFor(1, '0064.game', $game->start->format('Y-m-d\TH:i:s')));
        self::assertNull($source->rulesFor(1, '0064.game', '2031-01-01T10:00:00'));
        self::assertNotNull($source->rulesFor(1, '0064.game', null));
        self::assertNull($source->rulesFor(1, '0065.game', null));
        self::assertNull($source->rulesFor(2, '0064.game', null));
        self::assertNull($source->rulesFor(1, '../0064.game', null));
    }

    #[Test]
    public function points_of_a_style_that_is_on_and_no_hit_gives_leave_the_game_without_a_score(): void {
        $file = (string) file_get_contents(GoldenFixtures::dir() . 'evo6-0602022-0064-06-csgo.game');
        $with = static fn (string $key, string $values): ?LiveRules => LiveRules::fromContents(
            (string) preg_replace('/^' . $key . '\{.*\}#/m', $key . '{' . $values . '}#', $file),
        );

        self::assertNull($with('KNOCKOUTSTYLE', '0,100')?->unsupported);
        self::assertSame(LiveRules::UNSUPPORTED_KNOCKOUT, $with('KNOCKOUTSTYLE', '1,100')?->unsupported);
        self::assertSame(LiveRules::UNSUPPORTED_ACTIVITY, $with('ACTIVITYSTYLE', '1,250,0')?->unsupported);
        self::assertNull($with('SCORING', '-50,100'));
    }

    #[Test]
    public function the_time_a_hit_pack_is_out_comes_from_the_game_file(): void {
        $file = (string) file_get_contents(GoldenFixtures::dir() . 'evo6-0602022-0064-06-csgo.game');
        $with = static fn (string $stylex): ?LiveRules => LiveRules::fromContents(
            (string) preg_replace('/^STYLEX\{.*\}#/m', $stylex, $file),
        );
        $seconds = static fn (?LiveRules $rules): array => array_values(array_unique(array_column($rules->players ?? [], 'hitSeconds')));

        self::assertSame([8], $seconds($with('STYLEX{8,9999,999}#')));
        // Unknown time: no pack is shown out.
        self::assertSame([null], $seconds($with('STYLEX{0,9999,999}#')));
        self::assertSame([null], $seconds($with('')));
    }

    #[Test]
    public function the_players_account_comes_from_the_note_lac_wrote_into_the_group(): void {
        $file = (string) file_get_contents(GoldenFixtures::dir() . 'evo6-0602022-0064-06-csgo.game');
        $vest = array_key_first(LiveRules::fromContents($file)->players ?? []);
        $note = new LasermaxxLoadData(meta: ['p' . $vest . 'u' => '9-ABCDE'])->encodeMeta();
        $rules = LiveRules::fromContents((string) preg_replace('/^GROUP\{.*\}#/m', 'GROUP{,' . $note . ',0}#', $file));

        self::assertSame('9-ABCDE', $rules?->players[$vest]['code']);
    }

    /**
     * @return ResultsParser<*, *, *, *>
     */
    private function parser(): ResultsParser {
        $parser = ParserFactory::create('evo6', new GoldenGameModes());
        self::assertInstanceOf(ResultsParser::class, $parser);
        return $parser;
    }
}
