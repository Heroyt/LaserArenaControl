<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Install\Seeder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SeederLigaApiUrlTest extends TestCase
{
    #[Test]
    public function an_environment_without_the_variable_seeds_the_production_url(): void {
        self::assertSame('https://laserliga.cz/', Seeder::resolveLigaApiUrl([]));
        self::assertSame('https://laserliga.cz/', Seeder::resolveLigaApiUrl(['FEATURE_LEAGUE' => 'true']));
    }

    /** @return iterable<string, array{mixed}> */
    public static function unusableValues(): iterable {
        yield 'empty' => [''];
        yield 'blank' => ['  '];
        yield 'not a string' => [false];
        yield 'null' => [null];
    }

    #[Test]
    #[DataProvider('unusableValues')]
    public function an_unusable_value_falls_back_to_the_production_url(mixed $value): void {
        self::assertSame('https://laserliga.cz/', Seeder::resolveLigaApiUrl(['LIGA_API_URL' => $value]));
    }

    #[Test]
    public function the_variable_overrides_the_production_url(): void {
        self::assertSame(
            'http://127.0.0.1:9/',
            Seeder::resolveLigaApiUrl(['LIGA_API_URL' => ' http://127.0.0.1:9/ ']),
        );
    }

    #[Test]
    public function the_test_environment_names_a_url_that_is_not_production(): void {
        $url = $_ENV['LIGA_API_URL'] ?? getenv('LIGA_API_URL');

        self::assertIsString($url, 'phpunit.xml must set LIGA_API_URL.');
        self::assertNotSame(Seeder::DEFAULT_LIGA_API_URL, Seeder::resolveLigaApiUrl(['LIGA_API_URL' => $url]));
        self::assertStringNotContainsString('laserliga.cz', $url);
    }
}
