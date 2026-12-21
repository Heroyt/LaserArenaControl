<?php

declare(strict_types=1);

namespace Tests\Unit;

use Lsr\Helpers\Tools\Strings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StringsTest extends TestCase
{
    /**
     * @return string[][]
     */
    public static function camelCaseStrings(): array {
        return [
            ['file_number', 'fileNumber'],
            ['test string', 'testString'],
            ['camelCase', 'camelCase'],
            ['', ''],
            ['TestString', 'testString'],
            ['test', 'test'],
            ['Test', 'test'],
        ];
    }

    /**
     * @return string[][]
     */
    public static function pascalCaseStrings(): array {
        return [
            ['file_number', 'FileNumber'],
            ['test string', 'TestString'],
            ['camelCase', 'CamelCase'],
            ['', ''],
            ['TestString', 'TestString'],
            ['test', 'Test'],
            ['Test', 'Test'],
        ];
    }

    /**
     * @return string[][]
     */
    public static function snakeCaseStrings(): array {
        return [
            ['file_number', 'file_number'],
            ['test string', 'test_string'],
            ['camelCase', 'camel_case'],
            ['', ''],
            ['TestString', 'test_string'],
            ['test', 'test'],
            ['Test', 'test'],
        ];
    }

    #[DataProvider('camelCaseStrings')]
    public function test_to_camel_case(string $original, string $expected): void {
        $this::assertSame($expected, Strings::toCamelCase($original));
    }

    #[DataProvider('pascalCaseStrings')]
    public function test_to_pascal_case(string $original, string $expected): void {
        $this::assertSame($expected, Strings::toPascalCase($original));
    }

    #[DataProvider('snakeCaseStrings')]
    public function test_to_snake_case(string $original, string $expected): void {
        $this::assertSame($expected, Strings::toSnakeCase($original));
    }
}
