<?php

declare(strict_types=1);

namespace App\Core\Telemetry;

use Lsr\Logging\Interface\LogFilterInterface;
use Lsr\Logging\LogRecord;
use Throwable;

/**
 * What of a log record is exported. Free text never leaves the arena: the body is the listed message template, the
 * context is cut to {@see self::CONTEXT} and, of an exception, the class, the integer code and the places of the trace.
 * The files in logs/ keep everything.
 */
final class LogRedactionFilter implements LogFilterInterface
{
    /** The body of a record whose message is not listed; `code.file.path` and `code.line.number` say where it is from */
    public const string NOT_EXPORTED = 'Message not exported';

    /**
     * The message templates that may be exported: a constant message, or the constant start of one that carries values.
     * Only the template is exported, never what follows it. A new message is exported once it is listed here.
     */
    private const array MESSAGES = [
        'A database transaction was left open',
        'Agent result upload failed.',
        'Agent result upload not imported, the agent is asked to retry.',
        'Api request failed',
        'Cannot connect to the database! (',
        'Cannot execute command',
        'Cannot read the saved LaserLiga settings.',
        'Cannot save a game that is not finished yet.',
        'Cleared stale ORM model config cache after parser failure; retrying result import parse.',
        'EventService: Failed to trigger event',
        'Failed saving game into DB. ',
        'Failed to call GET /api/vests',
        'Failed to call POST /api/vests',
        'Failed to clear running game state after an empty game',
        'Failed to clear started game state after import',
        'Failed to delete group: ',
        'Failed to fetch tournament team from API',
        'Failed to fetch tournaments from API',
        'Failed to hide group: ',
        'Failed to list ORM model config cache files for import retry.',
        'Failed to parse GET /api/vests response',
        'Failed to save finished game after synchronization',
        'Failed to synchronize "',
        'Failed to synchronize games to public',
        'Game is empty',
        'Game synchronization failed for ',
        'Install failed',
        'Invalid Player object - ',
        'Invalid response ',
        'LaserLiga outbox: a game is saved without GameSaver, its delivery is delayed.',
        'LaserLiga outbox: delivery failed, it is tried again later.',
        'Log archive failed, the files were kept: ',
        'Music copy failed - ',
        'Music file does not exist - ',
        'Music sync failed: ',
        'Music upload failed: ',
        'No response from Gotenberg service',
        'PlayerProvider: public player lookup failed',
        'Request failed (',
        'Request failed: ',
        'Running command `',
        'Skipping result file: the console clock was not set (every GAME and TIMING date is empty or on 2000-01-01).',
        'Skipping unknown unfinished game event.',
        'The mapped mode is not in the catalogue.',
        'The snapshot of a load was not stored.',
        'This version of the file lost the results of vest(s) ',
        'Thrown Exception (',
        'TournamentProvider::assertProgressionSlotEditable blocked slot',
        'Vest sync failed',
        'Worker will be recycled after ',
    ];

    /** The context keys that are exported, each only when its value has this shape */
    private const array CONTEXT = [
        'attempt' => '/^\d{1,9}$/D',
        'kind'    => '/^[a-z_-]{1,32}$/D',
        'status'  => '/^\d{3}$/D',
        'system'  => '/^[a-z0-9_-]{1,32}$/Di',
    ];

    public function __invoke(LogRecord $record): LogRecord {
        $message = self::NOT_EXPORTED;
        foreach (self::MESSAGES as $template) {
            if (str_starts_with($record->message, $template)) {
                $message = rtrim($template, ' -:(`"');
                break;
            }
        }

        // FilteredStorage has normalized the context: an exception is an array of its parts
        $context = is_array($record->context) ? $record->context : [];
        $exported = self::caller();
        foreach (self::CONTEXT as $key => $shape) {
            $value = $context[$key] ?? null;
            if ((is_int($value) || is_string($value)) && preg_match($shape, (string) $value) === 1) {
                $exported[$key] = $value;
            }
        }
        $exception = $context['exception'] ?? null;
        if (is_array($exception) && is_string($exception['type'] ?? null) && is_a($exception['type'], Throwable::class, true)) {
            $exported['exception'] = ['type' => $exception['type'], 'trace' => self::places($exception)];
            if (is_int($exception['code'] ?? null)) {
                $exported['exception']['code'] = $exception['code'];
            }
        }

        return new LogRecord($record->level, $message, $exported, $record->loggerName);
    }

    /**
     * Where the application logged the record.
     *
     * @return array<string, int|string>
     */
    private static function caller(): array {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 20) as $frame) {
            $file = $frame['file'] ?? '';
            if (str_starts_with($file, ROOT) && ! str_starts_with($file, ROOT . 'vendor/') && ! str_starts_with($file, __DIR__)) {
                return ['code.file.path' => substr($file, strlen(ROOT)), 'code.line.number' => $frame['line'] ?? 0];
            }
        }
        return [];
    }

    /**
     * The files and lines of the throw and of the trace, without functions and arguments.
     *
     * @param array<array-key, mixed> $exception A normalized exception
     */
    private static function places(array $exception): string {
        $places = [];
        if (is_string($exception['file'] ?? null) && is_int($exception['line'] ?? null)) {
            $places[] = [$exception['file'], $exception['line']];
        }
        // PHP escapes line breaks in the arguments, so no argument can start a line
        if (is_string($exception['trace'] ?? null)
            && preg_match_all('/^#\d+ ([^(\n]+)\((\d+)\): /m', $exception['trace'], $frames, PREG_SET_ORDER) > 0) {
            foreach ($frames as $frame) {
                $places[] = [$frame[1], $frame[2]];
            }
        }

        $lines = [];
        foreach ($places as [$file, $line]) {
            $lines[] = 'at ' . (str_starts_with($file, ROOT) ? substr($file, strlen(ROOT)) : basename($file)) . ':' . $line;
        }
        return implode("\n", $lines);
    }
}
