<?php

declare(strict_types=1);

namespace App\Agent\Live;

use App\GameModels\Game\Lasermaxx\Evo6\Game;
use DateTimeImmutable;
use Lsr\Lg\Results\LaserMaxx\Evo6\ResultsParser;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads the rules from the result file of the running game in the results folder of the system. The console writes it,
 * with the scoring rules and the roster, when it arms the game, i.e. before the first hit; the parser that imports the
 * results reads it.
 */
final readonly class ResultFileLiveRules implements LiveRulesSource
{
    /** A game and everything the feed says of it lie at most this far from the start written in its file. */
    private const int MAX_START_DIFFERENCE_SECONDS = 3600;

    /**
     * @param ResultsParser<*, *, *, *> $parser The EVO-6 parser LAC imports with
     */
    public function __construct(
        private ResultsParser       $parser,
        private LiveSystemDirectory $systems,
        private ?LoggerInterface    $logger = null,
    ) {
    }

    public function rulesFor(int $systemId, string $game, ?string $gameTime): ?LiveRules {
        // `0000.game` is the game LAC prepares for the console, not one the console runs.
        if (preg_match('/^\d{4}\.game$/', $game) !== 1 || $game === '0000.game') {
            return null;
        }
        $dir = $this->systems->resultsDir($systemId);
        if ($dir === null || ! is_readable($dir . $game)) {
            return null;
        }
        try {
            $contents = file_get_contents($dir . $game);
            if ($contents === false || $contents === '') {
                return null;
            }
            $parsed = $this->parser->setSource($dir . $game, $contents)->parse();
            if ( ! $parsed instanceof Game) {
                return null;
            }
            // The numbering starts over after a reinstall of the console: a file of another game must not give its rules.
            if (
                $gameTime !== null
                && isset($parsed->start)
                && abs($parsed->start->getTimestamp() - new DateTimeImmutable($gameTime)->getTimestamp())
                > self::MAX_START_DIFFERENCE_SECONDS
            ) {
                return null;
            }
            return LiveRules::fromGame($parsed, $contents);
        } catch (Throwable $e) {
            $this->logger?->warning('Cannot read the rules of the live game from ' . $game . ': ' . $e->getMessage());
            return null;
        }
    }
}
