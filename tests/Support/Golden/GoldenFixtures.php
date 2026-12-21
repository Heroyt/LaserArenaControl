<?php

declare(strict_types=1);

namespace Tests\Support\Golden;

use App\Core\App;
use Nette\DI\Container;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Serializer\Serializer;

/**
 * The golden-file fixtures: sanitised `.game` files in `tests/Golden/games/`, each with the expected snapshot
 * (`<name>.golden.json`) next to it.
 */
final class GoldenFixtures
{
    public const string GAME_SUFFIX = '.game';
    public const string GOLDEN_SUFFIX = '.golden.json';

    public static function dir(): string {
        return ROOT . 'tests/Golden/games/';
    }

    /**
     * @return list<string> Absolute paths of all fixture `.game` files, sorted
     */
    public static function games(): array {
        $files = glob(self::dir() . '*' . self::GAME_SUFFIX);
        if ($files === false) {
            throw new RuntimeException('Cannot list ' . self::dir());
        }
        sort($files);
        return $files;
    }

    public static function goldenPath(string $gamePath): string {
        return substr($gamePath, 0, -strlen(self::GAME_SUFFIX)) . self::GOLDEN_SUFFIX;
    }

    /**
     * Compute the snapshot of a fixture and render it as the contents of its golden file.
     */
    public static function render(string $gamePath): string {
        $contents = file_get_contents($gamePath);
        if ($contents === false) {
            throw new RuntimeException('Cannot read ' . $gamePath);
        }
        $snapshot = new GoldenSnapshot(self::serializer())->build(basename($gamePath), $contents);
        return self::encode($snapshot);
    }

    /**
     * The application's DI container as it is after the bootstrap, captured once.
     *
     * Some other tests replace the global container and never restore it. Call this while the tests are collected
     * (the data provider does) and {@see self::useApplicationContainer()} before each golden test: the results then
     * do not depend on the order of the tests.
     */
    public static function applicationContainer(): Container {
        static $container = null;
        return $container ??= App::getContainer();
    }

    /**
     * Fill the per-class caches of the models (their DI extensions) from the application container.
     *
     * They are filled by the first game that is created and never refreshed, so a game created by some other test
     * with a replaced container would leave them empty for every later golden test. Create one game of each system
     * while the tests are collected.
     */
    public static function warmUp(): void {
        self::applicationContainer();
        $warm = [];
        foreach (self::games() as $game) {
            $contents = (string) file_get_contents($game);
            $system = preg_match('/SITE\{.*EVO-6 MAXX\}#/', $contents) === 1 ? 'evo6' : 'evo5';
            if (isset($warm[$system]) || str_contains(basename($game), '_error')) {
                continue;
            }
            self::render($game);
            $warm[$system] = true;
        }
    }

    public static function useApplicationContainer(): void {
        new ReflectionProperty(App::class, 'container')->setValue(null, self::applicationContainer());
    }

    /**
     * The application's own serializer service (the one `LigaApi` gets).
     */
    public static function serializer(): Serializer {
        $serializer = self::applicationContainer()->getService('symfony.serializer');
        assert($serializer instanceof Serializer);
        return $serializer;
    }

    /**
     * @param  array<string,mixed>  $snapshot
     */
    public static function encode(array $snapshot): string {
        return json_encode(
            $snapshot,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        ) . "\n";
    }

    /**
     * Rewrite the golden file of every fixture and delete golden files whose fixture is gone.
     *
     * @return array{written:int,changed:string[],removed:string[]}
     */
    public static function regenerate(): array {
        $written = 0;
        $changed = [];
        $known = [];
        foreach (self::games() as $game) {
            $golden = self::goldenPath($game);
            $known[$golden] = true;
            $new = self::render($game);
            $old = is_file($golden) ? file_get_contents($golden) : null;
            if ($old !== $new) {
                file_put_contents($golden, $new);
                $changed[] = basename($golden);
            }
            $written++;
        }
        $removed = [];
        foreach (glob(self::dir() . '*' . self::GOLDEN_SUFFIX) ?: [] as $golden) {
            if ( ! isset($known[$golden])) {
                unlink($golden);
                $removed[] = basename($golden);
            }
        }
        return ['written' => $written, 'changed' => $changed, 'removed' => $removed];
    }
}
