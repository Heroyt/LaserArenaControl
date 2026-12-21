<?php

declare(strict_types=1);

namespace Tests\Unit;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Golden\GoldenFixtures;

/**
 * Regression oracle for everything a player or LaserLiga sees about a game: parsed results, recalculated scores,
 * skill, trophies and the LaserLiga payload of every fixture in `tests/Golden/games/`.
 *
 * A failure is a change of those values. If the change is intended, run `composer golden:update` and review the
 * diff of the `*.golden.json` files in the pull request: that diff is the change of the game results.
 */
final class GoldenFileTest extends TestCase
{
    protected function setUp(): void {
        parent::setUp();
        GoldenFixtures::useApplicationContainer();
    }

    #[DataProvider('fixtures')]
    public function test_game_matches_golden_file(string $gamePath): void {
        $goldenPath = GoldenFixtures::goldenPath($gamePath);
        $this->assertFileExists(
            $goldenPath,
            'Missing golden file of ' . basename($gamePath) . ': run `composer golden:update` and review it.',
        );
        $expected = file_get_contents($goldenPath);
        $this->assertIsString($expected);

        $this->assertSame(
            $expected,
            GoldenFixtures::render($gamePath),
            basename($gamePath) . ' no longer produces ' . basename($goldenPath)
            . '. If the change is intended, run `composer golden:update` and review the diff.',
        );
    }

    public function test_every_golden_file_has_a_fixture(): void {
        $orphans = [];
        foreach (glob(GoldenFixtures::dir() . '*' . GoldenFixtures::GOLDEN_SUFFIX) ?: [] as $golden) {
            $game = substr($golden, 0, -strlen(GoldenFixtures::GOLDEN_SUFFIX)) . GoldenFixtures::GAME_SUFFIX;
            if ( ! is_file($game)) {
                $orphans[] = basename($golden);
            }
        }
        $this->assertSame([], $orphans, 'Golden files without a fixture: run `composer golden:update` to remove them.');
    }

    public function test_fixtures_cover_both_systems_and_edge_cases(): void {
        $systems = [];
        $unfinished = $errors = $parsed = 0;
        foreach (GoldenFixtures::games() as $game) {
            $golden = json_decode((string) file_get_contents(GoldenFixtures::goldenPath($game)), true, 512, JSON_THROW_ON_ERROR);
            $systems[$golden['system']] = ($systems[$golden['system']] ?? 0) + 1;
            if (isset($golden['error'])) {
                $errors++;
            } elseif ($golden['finished'] === false) {
                $unfinished++;
            } else {
                $parsed++;
            }
        }
        $this->assertGreaterThan(0, $systems['evo5'] ?? 0, 'No EVO-5 fixture');
        $this->assertGreaterThan(0, $systems['evo6'] ?? 0, 'No EVO-6 fixture');
        $this->assertGreaterThan(0, $parsed, 'No finished game fixture');
        $this->assertGreaterThan(0, $unfinished, 'No unfinished game fixture');
        $this->assertGreaterThan(0, $errors, 'No unparsable file fixture');
    }

    /**
     * @return Generator<string,array{string}>
     */
    public static function fixtures(): Generator {
        GoldenFixtures::warmUp(); // before any test can replace the DI container
        foreach (GoldenFixtures::games() as $game) {
            yield basename($game) => [$game];
        }
    }
}
