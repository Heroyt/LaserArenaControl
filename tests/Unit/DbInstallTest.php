<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Install\DbInstall;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DbInstallTest extends TestCase
{
    /** @return iterable<string, array{string, string|int, bool}> */
    public static function versions(): iterable {
        yield 'the version the table already has' => ['0.1.0', '0.1.0', false];
        yield 'an older version' => ['0.2', '0.1', false];
        yield 'a newer version' => ['0.1', '0.2', true];
        yield 'a fresh table' => ['0.0', '0.1.0', true];
        yield 'always' => ['9.9', 'always', true];
        yield 'an integer NEON key, applied' => ['1', 1, false];
        yield 'an integer NEON key, pending' => ['0.0', 1, true];
    }

    #[Test]
    #[DataProvider('versions')]
    public function a_modification_runs_only_while_the_table_version_is_lower(string $current, string|int $version, bool $pending): void {
        self::assertSame($pending, DbInstall::isModificationPending($current, $version));
    }
}
