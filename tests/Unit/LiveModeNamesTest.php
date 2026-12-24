<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\Live\LiveModeNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LiveModeNamesTest extends TestCase
{
    private const array LOAD_NAMES = ['01-T-DM' => 'Team deathmatch', '01-DM' => 'Deathmatch', '01-T-DM-VIP' => 'VIP'];
    private const array SYS_NAMES = ['TEAM' => 'Team deathmatch', 'ZOMBIE' => 'Zombie'];

    #[Test]
    #[DataProvider('codes')]
    public function a_console_code_gives_the_name_of_its_mode(string $code, ?string $name): void {
        self::assertSame($name, LiveModeNames::match($code, self::LOAD_NAMES, self::SYS_NAMES));
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function codes(): iterable {
        yield 'the load name itself' => ['01-DM', 'Deathmatch'];
        yield 'with variation suffixes' => ['01-t-dm-10-BM', 'Team deathmatch'];
        yield 'the longest load name wins' => ['01-T-DM-VIP-BM', 'VIP'];
        yield 'as the import, by a part of the code' => ['7-Zombie-team-outbreak', 'Zombie'];
        yield 'another word begins like a load name' => ['01-DMX', null];
        yield 'unknown' => ['09-NEW-10', null];
    }
}
