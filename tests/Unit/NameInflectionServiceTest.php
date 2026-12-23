<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\NameInflectionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NameInflectionServiceTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function namesWithNumbers(): iterable {
        yield 'a number after a space' => ['Player 05'];
        yield 'a number after an underscore' => ['Kuba_2'];
        yield 'a number at the end of a nickname' => ['Sniper99'];
        yield 'only a number' => ['007'];
    }

    #[DataProvider('namesWithNumbers')]
    public function test_a_name_in_a_highlight_keeps_its_number(string $name): void {
        self::assertSame($name, NameInflectionService::genitive($name));
        self::assertSame($name, NameInflectionService::accusative($name));
    }
}
