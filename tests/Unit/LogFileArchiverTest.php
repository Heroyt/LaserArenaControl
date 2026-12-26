<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\LogFileArchiver;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

final class LogFileArchiverTest extends TestCase
{
    private const int NOW = 1_800_000_000; // 2027-01-15 08:00 UTC

    private string $dir;

    protected function setUp(): void {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/lac-logs-' . bin2hex(random_bytes(6)) . '/';
        mkdir($this->dir . 'sub', 0777, true);
    }

    protected function tearDown(): void {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    #[Test]
    public function young_files_stay_and_old_files_are_archived_and_then_deleted(): void {
        $this->log('cron-2027-01-15.log', 'today');
        $this->log('cron-2027-01-14.log', 'yesterday');
        $this->log('cron-2027-01-10.log', 'old 1');
        $this->log('cron-2027-01-09.log', 'old 2');
        $this->log('sub/db-2027-01-02.log', 'old in a directory');
        $this->log('cron.log', 'not a daily log');

        $errors = (new LogFileArchiver('-2 days'))->archive($this->dir, $this->dir . 'archive/', self::NOW);

        self::assertSame([], $errors);
        self::assertFileExists($this->dir . 'cron-2027-01-15.log');
        self::assertFileExists($this->dir . 'cron-2027-01-14.log');
        self::assertFileExists($this->dir . 'cron.log');
        self::assertFileDoesNotExist($this->dir . 'cron-2027-01-10.log');
        self::assertFileDoesNotExist($this->dir . 'cron-2027-01-09.log');
        self::assertFileDoesNotExist($this->dir . 'sub/db-2027-01-02.log');
        self::assertSame(
            ['cron-2027-01-09.log' => 'old 2', 'cron-2027-01-10.log' => 'old 1'],
            $this->zipContents($this->zip('cron', '2027-01-10')),
        );
        self::assertSame(
            ['sub/db-2027-01-02.log' => 'old in a directory'],
            $this->zipContents($this->zip('db', '2027-01-02')),
        );
    }

    #[Test]
    public function a_failed_archive_deletes_nothing_and_the_other_weeks_are_still_archived(): void {
        $this->log('cron-2027-01-02.log', 'failing week');
        $this->log('cron-2027-01-10.log', 'good week');
        // A directory where the zip of the first week belongs: it cannot be opened as an archive.
        mkdir($this->zip('cron', '2027-01-02'), 0777, true);

        $errors = (new LogFileArchiver('-2 days'))->archive($this->dir, $this->dir . 'archive/', self::NOW);

        self::assertCount(1, $errors);
        self::assertStringContainsString('cron-' . date('Y-m-W', strtotime('2027-01-02')), $errors[0]);
        self::assertSame('failing week', file_get_contents($this->dir . 'cron-2027-01-02.log'));
        self::assertFileDoesNotExist($this->dir . 'cron-2027-01-10.log');
        self::assertSame(['cron-2027-01-10.log' => 'good week'], $this->zipContents($this->zip('cron', '2027-01-10')));
    }

    #[Test]
    public function an_unreadable_file_is_kept_when_it_cannot_be_archived(): void {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('root reads any file, so a file cannot be made unreadable.');
        }
        $this->log('cron-2027-01-10.log', 'unreadable');
        chmod($this->dir . 'cron-2027-01-10.log', 0000);

        $errors = (new LogFileArchiver('-2 days'))->archive($this->dir, $this->dir . 'archive/', self::NOW);

        chmod($this->dir . 'cron-2027-01-10.log', 0644);
        self::assertNotSame([], $errors);
        self::assertFileExists($this->dir . 'cron-2027-01-10.log');
    }

    #[Test]
    public function a_directory_or_a_broken_link_named_like_a_log_is_left_alone(): void {
        mkdir($this->dir . 'cron-2027-01-10.log');
        symlink($this->dir . 'missing', $this->dir . 'cron-2027-01-09.log');
        $this->log('cron-2027-01-08.log', 'a real log');

        $errors = (new LogFileArchiver('-2 days'))->archive($this->dir, $this->dir . 'archive/', self::NOW);

        self::assertSame([], $errors);
        self::assertDirectoryExists($this->dir . 'cron-2027-01-10.log');
        self::assertTrue(is_link($this->dir . 'cron-2027-01-09.log'));
        self::assertFileDoesNotExist($this->dir . 'cron-2027-01-08.log');
        self::assertSame(['cron-2027-01-08.log' => 'a real log'], $this->zipContents($this->zip('cron', '2027-01-08')));
    }

    #[Test]
    public function an_empty_archive_left_by_an_interrupted_run_is_replaced(): void {
        $this->log('cron-2027-01-10.log', 'old');
        mkdir($this->dir . 'archive');
        touch($this->zip('cron', '2027-01-10'));

        $errors = (new LogFileArchiver('-2 days'))->archive($this->dir, $this->dir . 'archive/', self::NOW);

        self::assertSame([], $errors);
        self::assertFileDoesNotExist($this->dir . 'cron-2027-01-10.log');
        self::assertSame(['cron-2027-01-10.log' => 'old'], $this->zipContents($this->zip('cron', '2027-01-10')));
    }

    #[Test]
    public function expired_request_logs_and_their_archives_are_deleted_and_nothing_else(): void {
        mkdir($this->dir . 'archive');
        $old = self::NOW - 40 * 86400;
        $young = self::NOW - 20 * 86400;
        $files = [
            'guzzle-2026-12-06.log'      => $old,
            'archive/guzzle-2026-12-49.zip' => $old,
            'logs.zip'                   => $old,
            'guzzle-2026-12-26.log'      => $young,
            'archive/guzzle-2026-12-52.zip' => $young,
            'cron-2026-12-06.log'        => $old,
            'archive/cron-2026-12-49.zip' => $old,
        ];
        foreach ($files as $file => $time) {
            file_put_contents($this->dir . $file, 'x');
            touch($this->dir . $file, $time);
        }

        $errors = (new LogFileArchiver(maxRequestLogLife: '-1 month'))->removeExpired($this->dir, self::NOW);

        self::assertSame([], $errors);
        self::assertSame(
            ['guzzle-2026-12-26.log', 'archive/guzzle-2026-12-52.zip', 'cron-2026-12-06.log', 'archive/cron-2026-12-49.zip'],
            array_values(array_filter(array_keys($files), fn (string $file): bool => is_file($this->dir . $file))),
        );
    }

    /**
     * The archive of a log name and the week of a date.
     */
    private function zip(string $name, string $date): string {
        return $this->dir . 'archive/' . $name . '-' . date('Y-m-W', (int) strtotime($date)) . '.zip';
    }

    private function log(string $name, string $contents): void {
        file_put_contents($this->dir . $name, $contents);
        // The age comes from the file name, not from the file time.
        touch($this->dir . $name, self::NOW);
    }

    /**
     * @return array<string,string>
     */
    private function zipContents(string $zipPath): array {
        $zip = new ZipArchive();
        self::assertTrue($zip->open($zipPath, ZipArchive::RDONLY));
        $contents = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $contents[$name] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        ksort($contents);
        return $contents;
    }
}
