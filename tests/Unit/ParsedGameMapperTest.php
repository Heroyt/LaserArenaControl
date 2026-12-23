<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Game\Application\DomainImport;
use App\Game\Application\DomainImportShadow;
use App\Game\Application\ParsedGameMapper;
use App\GameModels\Game\Lasermaxx\Game as LaserMaxxGame;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\Player;
use Lsr\LgDomain\Skill\NoGuns;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Golden\FixedRegressionStatCalculator;
use Tests\Support\Golden\GoldenFixtures;
use Tests\Support\Golden\GoldenSnapshot;
use Tests\Support\RecordingLogger;

/**
 * The parsed game on the domain keeps what the golden files say the parser read, and the shadow run beside the import
 * only reports.
 */
final class ParsedGameMapperTest extends TestCase
{
    protected function setUp(): void {
        GoldenFixtures::useApplicationContainer();
    }

    /** @return iterable<string, array{string}> Every finished golden game */
    public static function finishedGames(): iterable {
        GoldenFixtures::warmUp();
        foreach (GoldenFixtures::games() as $path) {
            $golden = json_decode((string) file_get_contents(GoldenFixtures::goldenPath($path)), true);
            if (is_array($golden) && ($golden['finished'] ?? false) === true) {
                yield basename($path) => [$path];
            }
        }
    }

    #[Test]
    #[DataProvider('finishedGames')]
    public function the_domain_game_holds_every_number_of_the_parsed_file(string $path): void {
        $golden = json_decode((string) file_get_contents(GoldenFixtures::goldenPath($path)), true, 512, JSON_THROW_ON_ERROR);
        $game = (new ParsedGameMapper())->map(self::parse($path, $golden['system']));
        $parsed = $golden['parsed'];

        foreach ($parsed['players'] as $expected) {
            $player = $game->player($expected['vest']);
            self::assertInstanceOf(Player::class, $player);
            $fields = ['score', 'shots', 'accuracy', 'hits', 'deaths', 'position', 'hitsOther', 'hitsOwn', 'deathsOther', 'deathsOwn'];
            foreach ($fields as $field) {
                self::assertSame($expected[$field], $player->{$field}, $field . ' of the vest ' . $expected['vest']);
            }
            $hits = [];
            foreach ($player->hitsOnPlayers() as $hit) {
                if ($hit->count !== 0) {
                    // The golden file leaves the zero counts out.
                    $hits[$hit->target->vest] = $hit->count;
                }
            }
            ksort($hits);
            self::assertEquals($expected['hitPlayers'] ?? [], $hits, 'hits of the vest ' . $expected['vest']);
        }
        self::assertCount(count($parsed['players']), $game->players());
        foreach ($parsed['teams'] as $expected) {
            $team = $game->team($expected['color']);
            self::assertSame([$expected['score'], $expected['position']], [$team?->score, $team?->position]);
        }
        $scoring = $game->settings?->scoring;
        self::assertSame(
            [$parsed['scoring']['deathOwn'], $parsed['scoring']['hitOwn'], $parsed['scoring']['highscore']],
            [$scoring?->deathOwn, $scoring?->hitOwn, $scoring?->highscore],
        );
    }

    #[Test]
    public function the_shadow_run_reports_skill_differences_only_when_switched_on(): void {
        [$path] = iterator_to_array(self::finishedGames(), false)[0];
        $golden = json_decode((string) file_get_contents(GoldenFixtures::goldenPath($path)), true, 512, JSON_THROW_ON_ERROR);
        $saved = self::parse($path, $golden['system']);
        $import = new DomainImport(new ParsedGameMapper(), new FixedRegressionStatCalculator(), new NoGuns());

        $logger = new RecordingLogger();
        (new DomainImportShadow($import, $logger))->run($saved);
        self::assertSame([], $logger->records);

        (new DomainImportShadow($import, $logger, true))->run($saved);
        self::assertCount(1, $logger->records);
        self::assertSame('info', $logger->records[0]['level']);
        // The legacy skill of this game was never calculated: every player differs.
        self::assertCount($saved->players->count(), $logger->records[0]['context']['skillDifferences']);

        // A game the domain cannot take never fails the import.
        $saved->start = null;
        (new DomainImportShadow($import, $logger, true))->run($saved);
        self::assertSame('warning', $logger->records[1]['level']);
    }

    private static function parse(string $path, string $system): LaserMaxxGame {
        // The parser warns on the older files the golden tests record; that is not what is tested here.
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            $game = (new GoldenSnapshot(GoldenFixtures::serializer()))->parse(
                $system,
                basename($path),
                (string) file_get_contents($path),
            );
        } finally {
            restore_error_handler();
        }
        self::assertInstanceOf(LaserMaxxGame::class, $game);

        return $game;
    }
}
