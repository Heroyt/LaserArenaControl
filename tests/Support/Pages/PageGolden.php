<?php

declare(strict_types=1);

namespace Tests\Support\Pages;

use PHPUnit\Framework\Assert;
use RuntimeException;

/**
 * What the pages show today, committed in `tests/Golden/pages/`. `UPDATE_PAGE_GOLDEN=1` records it again; the diff of
 * the files is then the change of what staff and players see.
 */
final class PageGolden
{
    /** @param array<array-key, mixed> $actual */
    public static function assert(string $name, array $actual): void {
        $file = ROOT . 'tests/Golden/pages/' . $name . '.golden.json';
        $json = json_encode(
            $actual,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ) . "\n";
        if (getenv('UPDATE_PAGE_GOLDEN') === '1') {
            if ( ! is_dir(dirname($file)) && ! mkdir(dirname($file), 0o777, true)) {
                throw new RuntimeException('Cannot create ' . dirname($file));
            }
            file_put_contents($file, $json);
        }
        Assert::assertFileExists($file, 'Record it with UPDATE_PAGE_GOLDEN=1');
        Assert::assertSame((string) file_get_contents($file), $json);
    }
}
