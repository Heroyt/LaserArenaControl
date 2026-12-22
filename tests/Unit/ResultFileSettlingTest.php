<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ResultFileSettling;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ResultFileSettlingTest extends TestCase
{
    private string $dir;

    protected function setUp(): void {
        $this->dir = sys_get_temp_dir() . '/lac-settling-' . uniqid('', true);
        mkdir($this->dir);
    }

    protected function tearDown(): void {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    #[Test]
    public function a_file_is_due_only_after_it_stayed_unchanged_between_two_looks(): void {
        $settling = new ResultFileSettling(settleSeconds: 4, recheckSeconds: 60);
        $file = $this->write('0001.game', 'armed', mtime: 100);

        self::assertSame([], $settling->due($this->dir, [$file], 1000));
        // Looked at again too soon to tell.
        self::assertSame([], $settling->due($this->dir, [$file], 1002));
        self::assertSame([$file], $settling->due($this->dir, [$file], 1005));
    }

    #[Test]
    public function a_file_the_console_is_writing_is_not_due(): void {
        $settling = new ResultFileSettling(settleSeconds: 4, recheckSeconds: 60);
        $content = 'a';
        $file = $this->write('0001.game', $content, mtime: 100);
        $settling->due($this->dir, [$file], 1000);

        foreach ([1005, 1010, 1015] as $i => $now) {
            // Grows with the same modification time: the clock of the console PC is not ours to trust.
            $content .= 'a';
            $this->write('0001.game', $content, mtime: 100);
            self::assertSame([], $settling->due($this->dir, [$file], $now), 'look ' . $i);
        }

        self::assertSame([$file], $settling->due($this->dir, [$file], 1020));
    }

    #[Test]
    public function an_unchanged_file_is_due_again_only_after_the_recheck_interval(): void {
        $settling = new ResultFileSettling(settleSeconds: 4, recheckSeconds: 60);
        $file = $this->write('0001.game', 'final', mtime: 100);
        $settling->due($this->dir, [$file], 1000);
        self::assertSame([$file], $settling->due($this->dir, [$file], 1005));

        self::assertSame([], $settling->due($this->dir, [$file], 1010));
        self::assertSame([], $settling->due($this->dir, [$file], 1060));
        self::assertSame([$file], $settling->due($this->dir, [$file], 1065));
    }

    #[Test]
    public function a_rewritten_file_is_due_again_once_it_settles(): void {
        $settling = new ResultFileSettling(settleSeconds: 4, recheckSeconds: 60);
        $file = $this->write('0001.game', 'provisional', mtime: 100);
        $settling->due($this->dir, [$file], 1000);
        $settling->due($this->dir, [$file], 1005);

        // The final version comes minutes later.
        $this->write('0001.game', 'final scores', mtime: 280);
        self::assertSame([], $settling->due($this->dir, [$file], 1200));
        self::assertSame([$file], $settling->due($this->dir, [$file], 1205));
    }

    #[Test]
    public function an_empty_or_vanished_file_is_never_due(): void {
        $settling = new ResultFileSettling(settleSeconds: 4, recheckSeconds: 60);
        $empty = $this->write('0001.game', '', mtime: 100);
        $missing = $this->dir . '/0002.game';

        $settling->due($this->dir, [$empty, $missing], 1000);

        self::assertSame([], $settling->due($this->dir, [$empty, $missing], 1005));
    }

    private function write(string $name, string $content, int $mtime): string {
        $file = $this->dir . '/' . $name;
        file_put_contents($file, $content);
        touch($file, $mtime);

        return $file;
    }
}
