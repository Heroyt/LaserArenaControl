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

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function czechNames(): iterable {
        yield 'a man in -a' => ['Honza', 'Honzy'];
        yield 'a soft consonant before -a' => ['Nikča', 'Nikči'];
        yield 'a hooked consonant before -a' => ['Péťa', 'Péti'];
        yield 'a word in -a of either gender' => ['Žížala', 'Žížaly'];
        yield 'a name in -ice' => ['Vlčice', 'Vlčice'];
        yield 'a diminutive' => ['Matýsek', 'Matýska'];
        yield 'a man in -ík' => ['Rychlík', 'Rychlíka'];
        yield 'capitals' => ['HONZA', 'HONZY'];
        yield 'two words' => ['Kapitán Korek', null];
        yield 'a nickname with a number' => ['Ondra_99', null];
        yield 'an ending that may or may not change' => ['Medvěd', null];
    }

    #[DataProvider('czechNames')]
    public function test_a_czech_genitive_is_given_only_when_certain(string $name, ?string $genitive): void {
        self::assertSame($genitive, NameInflectionService::czechGenitive($name));
    }
}
