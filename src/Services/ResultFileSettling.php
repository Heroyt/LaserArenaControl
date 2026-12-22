<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Which result files are finished writing and due for a look of the periodic results scan.
 *
 * The console writes a result file several times (armed, entry, game over with provisional scores, final), the last
 * one possibly minutes after the game. A file is due when its size and modification time did not change between two
 * looks, and again now and then afterwards, so a failed or lost import is retried. The comparison is between two looks,
 * not with the local clock: the modification times of a mounted share are those of the console PC.
 *
 * The memory lives in the scheduler process: after a restart every file waits for its second look once more.
 */
class ResultFileSettling
{
    /** @var array<string, array<string, array{string, int, int|null}>> directory => file => [signature, since, last due] */
    private array $directories = [];

    /**
     * @param int $settleSeconds  How long a file must stay unchanged
     * @param int $recheckSeconds How often an unchanged file is due again
     */
    public function __construct(
        private readonly int $settleSeconds = 4,
        private readonly int $recheckSeconds = 60,
    ) {
    }

    /**
     * @param list<string> $files All result files of the directory
     * @param int          $now   Timestamp of this look
     *
     * @return list<string> The files to import now
     */
    public function due(string $directory, array $files, int $now): array {
        clearstatcache();
        $previous = $this->directories[$directory] ?? [];
        $current = [];
        $due = [];

        foreach ($files as $file) {
            $stat = @stat($file);
            // An empty file is one the console only just created.
            if ($stat === false || $stat['size'] === 0) {
                continue;
            }

            $signature = $stat['mtime'] . ':' . $stat['size'];
            [$seenSignature, $since, $lastDue] = $previous[$file] ?? [null, $now, null];
            if ($seenSignature !== $signature) {
                $current[$file] = [$signature, $now, null];
                continue;
            }

            if ($now - $since >= $this->settleSeconds && ($lastDue === null || $now - $lastDue >= $this->recheckSeconds)) {
                $lastDue = $now;
                $due[] = $file;
            }
            $current[$file] = [$signature, $since, $lastDue];
        }

        $this->directories[$directory] = $current;

        return $due;
    }
}
