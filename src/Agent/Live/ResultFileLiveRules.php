<?php

declare(strict_types=1);

namespace App\Agent\Live;

use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads the rules from the result file of the running game in the results folder of the system. The console writes it,
 * with the scoring rules and the roster, when it arms the game, i.e. before the first hit.
 *
 * Only the few lines the live screens need are read ({@see LiveRules::fromContents()}), not with the import's parser:
 * that one looks up and saves players and groups and asks LaserLiga, which a request of the live feed must not wait for.
 */
final readonly class ResultFileLiveRules implements LiveRulesSource
{
    /** A game and everything the feed says of it lie at most this far from the start written in its file. */
    private const int MAX_START_DIFFERENCE_SECONDS = 3600;

    public function __construct(
        private LiveSystemDirectory $systems,
        private ?LoggerInterface    $logger = null,
    ) {
    }

    public function version(int $systemId, string $game): ?string {
        $path = $this->path($systemId, $game);
        if ($path === null) {
            return null;
        }
        clearstatcache(true, $path);
        $stat = @stat($path);
        return $stat === false ? null : $stat['mtime'] . ':' . $stat['size'];
    }

    public function rulesFor(int $systemId, string $game, ?string $gameTime): ?LiveRules {
        $path = $this->path($systemId, $game);
        if ($path === null || ! is_readable($path)) {
            return null;
        }
        try {
            $contents = file_get_contents($path);
            if ($contents === false) {
                return null;
            }
            // The numbering starts over after a reinstall of the console: a file of another game must not give its rules.
            $startedAt = LiveRules::startedAt($contents);
            if (
                $gameTime !== null
                && $startedAt !== null
                && abs($startedAt->getTimestamp() - new DateTimeImmutable($gameTime)->getTimestamp())
                > self::MAX_START_DIFFERENCE_SECONDS
            ) {
                return null;
            }
            return LiveRules::fromContents($contents);
        } catch (Throwable $e) {
            $this->logger?->warning('Cannot read the rules of the live game from ' . $game . ': ' . $e->getMessage());
            return null;
        }
    }

    private function path(int $systemId, string $game): ?string {
        // `0000.game` is the game LAC prepares for the console, not one the console runs.
        if (preg_match('/^\d{4}\.game$/', $game) !== 1 || $game === '0000.game') {
            return null;
        }
        $dir = $this->systems->resultsDir($systemId);
        return $dir === null || ! is_file($dir . $game) ? null : $dir . $game;
    }
}
