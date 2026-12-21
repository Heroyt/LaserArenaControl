<?php

declare(strict_types=1);

namespace Tests\Unit;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Golden\GameFileSanitiser;
use Tests\Support\Golden\GoldenFixtures;

/**
 * The golden-file fixtures are committed, so they must never carry a real name, user code or result link.
 */
final class GameFileSanitiserTest extends TestCase
{
    /** Every personal field of a committed fixture matches the pattern of the fake values. */
    #[DataProvider('fixtures')]
    public function test_fixture_has_only_fake_personal_data(string $gamePath): void {
        $contents = file_get_contents($gamePath);
        $this->assertIsString($contents);

        $this->assertSame(
            [],
            new GameFileSanitiser()->findPersonalData($contents),
            basename($gamePath) . ' contains real personal data: add files with `composer golden:add -- <file>`.',
        );
    }

    /** A fixture that went through the sanitiser stays byte-identical when it is sanitised again. */
    #[DataProvider('fixtures')]
    public function test_fixture_is_already_sanitised(string $gamePath): void {
        $contents = file_get_contents($gamePath);
        $this->assertIsString($contents);

        $this->assertSame($contents, new GameFileSanitiser()->sanitise($contents));
    }

    public function test_replaces_names_stably_and_keeps_everything_else(): void {
        $meta = $this->encodeMeta([
            'music'     => 10,
            'mode'      => '1-TEAM-DEATHMACH10',
            'loadTime'  => 1590500000,
            'groupName' => 'Třída 5B',
            'p1n'       => 'Žaneta',
            'p1u'       => '1-ABCDE',
            'p2n'       => 'Bob',
            't1n'       => 'Naši',
            't2n'       => 'Modrý tým',
            'hash'      => md5('1-team-deathmach10;1-Alice;2-Bob;3-Alice'),
        ]);
        $original = "SITE{1,0504011,EVO-5 MAXX}#\r\n"
            . "GAME{1,Our birthday party,20200526134715,20200526135737,3}#\r\n"
            . "STYLE{1-TEAM-DEATHMACH10,Popis s \xE9 v ANSI,1,10, 0}#\r\n"
            . "GROUP{,{$meta}}#\r\n"
            . "PACK{1,Alice,1,0,0,0,0}#\r\n"
            . "PACK{2,Bob,2,0,0,0,0}#\r\n"
            . "PACK{3,Alice,1,0,0,0,0}#\r\n"
            . "TEAM{1,Our Gang,2}#\r\n"
            . "TEAM{2,Blue Team,1}#\r\n"
            . "PACKX{1,100,10,5,5,1,https://my.lasermaxx.com/abc1234}#\r\n"
            . "PACKX{2,100,10,5,5,1,}#\r\n";

        $clean = new GameFileSanitiser()->sanitise($original);

        // Names: the same original name always gets the same fake name, in file order.
        $this->assertStringContainsString("PACK{1,Player 01,1,0,0,0,0}#\r\n", $clean);
        $this->assertStringContainsString("PACK{2,Player 02,2,0,0,0,0}#\r\n", $clean);
        $this->assertStringContainsString("PACK{3,Player 01,1,0,0,0,0}#\r\n", $clean);
        // Teams: custom names are replaced, the console's colour names stay.
        $this->assertStringContainsString("TEAM{1,Fake team 1,2}#\r\n", $clean);
        $this->assertStringContainsString("TEAM{2,Blue Team,1}#\r\n", $clean);
        // Free-text group title and result link.
        $this->assertStringContainsString("GAME{1,Fake group,20200526134715", $clean);
        $this->assertStringContainsString('https://my.lasermaxx.com/fake001}#', $clean);
        $this->assertStringNotContainsString('abc1234', $clean);

        // Everything that is not personal is untouched, byte for byte (also the ANSI byte and the line endings).
        $keep = static fn (string $contents): array => array_values(array_filter(
            explode("\r\n", $contents),
            static fn (string $line) => preg_match('/^(PACK|TEAM|GAME|GROUP|PACKX)\{/', $line) !== 1,
        ));
        $this->assertSame($keep($original), $keep($clean));

        // The metadata: fake names and codes, valid integrity hash, same other keys.
        $decoded = $this->decodeMeta($clean);
        $this->assertSame('Player 01', $decoded['p1n']);
        $this->assertSame('Player 02', $decoded['p2n']);
        $this->assertSame('1-FK001', $decoded['p1u']);
        $this->assertSame('Fake team 1', $decoded['t1n']);
        $this->assertSame('Modrý tým', $decoded['t2n']);
        $this->assertSame(
            md5('1-team-deathmach10;1-Player 01;2-Player 02;3-Player 01'),
            $decoded['hash'],
            'The metadata hash must keep matching the (fake) player names, or the parser would drop the metadata.',
        );
        $this->assertSame(10, $decoded['music']);
        $this->assertSame('Fake group', $decoded['groupName']);
        $this->assertSame(1590500000, $decoded['loadTime']);

        $this->assertSame([], new GameFileSanitiser()->findPersonalData($clean));
        $this->assertSame($clean, new GameFileSanitiser()->sanitise($clean), 'Sanitising twice changes nothing.');
        $this->assertNotSame([], new GameFileSanitiser()->findPersonalData($original));
    }

    public function test_keeps_an_invalid_metadata_hash_invalid(): void {
        $meta = $this->encodeMeta(['p1n' => 'Alice', 'hash' => 'not-the-hash-of-this-game']);
        $clean = new GameFileSanitiser()->sanitise(
            "STYLE{1-TEAM-DEATHMACH10,x,1,10, 0}#\nGROUP{,{$meta}}#\nPACK{1,Alice,1,0,0,0,0}#\n",
        );

        $this->assertSame('not-the-hash-of-this-game', $this->decodeMeta($clean)['hash']);
    }

    /**
     * @return Generator<string,array{string}>
     */
    public static function fixtures(): Generator {
        foreach (GoldenFixtures::games() as $game) {
            yield basename($game) => [$game];
        }
    }

    /**
     * @param  array<string,mixed>  $data
     */
    private function encodeMeta(array $data): string {
        return base64_encode((string) gzdeflate((string) gzdeflate(json_encode($data, JSON_THROW_ON_ERROR), 9), 9));
    }

    /**
     * @return array<string,mixed>
     */
    private function decodeMeta(string $contents): array {
        $this->assertSame(1, preg_match('/GROUP\{[^,}]*,([^}]*)\}#/', $contents, $m));
        $json = gzinflate((string) gzinflate((string) base64_decode($m[1], true)));
        $this->assertIsString($json);
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }
}
