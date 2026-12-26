<?php

declare(strict_types=1);

namespace Tests\Support\Pages;

use Closure;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\IncompleteTest;
use PHPUnit\Framework\SkippedTest;
use RuntimeException;

/**
 * What the pages show today, committed in `tests/Golden/pages/`. `UPDATE_PAGE_GOLDEN=1` records it again; the diff of
 * the files is then the change of what staff and players see.
 *
 * The second run (`LAC_TEST_UNIFIED=1`, group `golden`) renders the same pages with the switch to the unified game tables
 * on, over migrated games and without the legacy ones ({@see UnifiedPageRun}), and compares them with the same files.
 * The pages that cannot pass yet are listed in {@see UnmovedPages}.
 */
final class PageGolden
{
    public static function unified(): bool {
        return getenv('LAC_TEST_UNIFIED') === '1';
    }

    /**
     * A recorded page, in either run.
     *
     * @param Closure(): (array<array-key, mixed>|null) $page Asks for the page, asserts what it has to and answers what
     *                                                        is compared with the recorded one; null: nothing is
     */
    public static function page(string $name, Closure $page): void {
        $check = static function () use ($name, $page): void {
            $actual = $page();
            if ($actual !== null) {
                self::assert($name, $actual);
            }
        };
        if ( ! self::unified() || ! in_array($name, UnmovedPages::NAMES, true)) {
            $check();
            return;
        }
        try {
            $check();
        } catch (SkippedTest | IncompleteTest $e) {
            throw $e;
        } catch (AssertionFailedError $e) {
            // Only what the page shows may fail: an error of the run itself, such as a page's process that died, is not
            // the expected one and fails the test
            Assert::markTestIncomplete('Not moved to the unified tables yet: ' . $name . "\n" . $e->getMessage());
        }
        Assert::fail($name . ' passes with the switch on: remove it from ' . UnmovedPages::class);
    }

    /** @param array<array-key, mixed> $actual */
    public static function assert(string $name, array $actual): void {
        $file = ROOT . 'tests/Golden/pages/' . $name . '.golden.json';
        $json = json_encode(
            $actual,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ) . "\n";
        // Never from the second run: it is compared with what the legacy tables showed
        if (getenv('UPDATE_PAGE_GOLDEN') === '1' && ! self::unified()) {
            if ( ! is_dir(dirname($file)) && ! mkdir(dirname($file), 0o777, true)) {
                throw new RuntimeException('Cannot create ' . dirname($file));
            }
            file_put_contents($file, $json);
        }
        // Not an assertion: a page that is expected to fail must not pass for lack of its recording
        if ( ! is_file($file)) {
            throw new RuntimeException('Not recorded, record it with UPDATE_PAGE_GOLDEN=1: ' . $file);
        }
        Assert::assertSame((string) file_get_contents($file), $json);
    }
}
