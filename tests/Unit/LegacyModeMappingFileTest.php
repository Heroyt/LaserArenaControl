<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Game\Infrastructure\LegacyModeMappingFile;
use InvalidArgumentException;
use Lsr\LgDomain\Game\System;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LegacyModeMappingFileTest extends TestCase
{
    private string $file = '';

    protected function tearDown(): void {
        if ($this->file !== '') {
            unlink($this->file);
        }
    }

    #[Test]
    public function a_mode_is_found_by_its_title_or_its_legacy_id_and_nothing_else(): void {
        $mapping = LegacyModeMappingFile::load(
            $this->write('{"byTitle": {"3-TEAM-CSGO-BM": ["csgo", "bm"]}, "byId": {"3": ["csgo", null]}}'),
        );

        self::assertSame('bm', $mapping->resolve(System::Evo5, '3-team-csgo-bm', null)?->presetCode);
        self::assertSame('csgo', $mapping->resolve(System::Evo5, 'unknown', 3)?->modeCode);
        self::assertNull($mapping->resolve(System::Evo5, '3-team-csgo', 4));
    }

    #[Test]
    #[DataProvider('broken')]
    public function a_broken_file_is_refused(string $contents): void {
        $this->expectException(InvalidArgumentException::class);

        LegacyModeMappingFile::load($this->write($contents));
    }

    /** @return iterable<string, array{string}> */
    public static function broken(): iterable {
        yield 'not JSON' => ['{'];
        yield 'a mapping of no mode' => ['{"byTitle": {}}'];
        yield 'another section' => ['{"titles": {}}'];
        yield 'a code without a preset' => ['{"byTitle": {"A": ["csgo"]}}'];
        yield 'a legacy id that is not a number' => ['{"byId": {"3x": ["csgo", null]}}'];
    }

    private function write(string $contents): string {
        $file = tempnam(sys_get_temp_dir(), 'mapping');
        self::assertIsString($file);
        file_put_contents($file, $contents);
        $this->file = $file;

        return $file;
    }
}
