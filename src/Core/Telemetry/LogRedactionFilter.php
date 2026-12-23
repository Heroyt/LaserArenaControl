<?php

declare(strict_types=1);

namespace App\Core\Telemetry;

use Lsr\Logging\Interface\LogFilterInterface;
use Lsr\Logging\LogRecord;
use Throwable;

/**
 * What of a log record is exported: the redacted message and, of the context, only the exception (class, redacted
 * message, frames). The files in logs/ keep everything.
 */
final class LogRedactionFilter implements LogFilterInterface
{
    public function __invoke(LogRecord $record): LogRecord {
        $exception = $record->context instanceof Throwable
            ? $record->context
            : (is_array($record->context) ? ($record->context['exception'] ?? null) : null);
        $context = [];
        if ($exception instanceof Throwable) {
            $context['exception'] = [
                'type'    => $exception::class,
                'message' => Redactor::text($exception->getMessage()),
                'trace'   => Redactor::stackTrace($exception->getTraceAsString()),
            ];
        }

        // A trace logged as the message (Logger::exception()) loses its arguments as well
        $message = preg_match('/^#0 /', $record->message) === 1
            ? Redactor::stackTrace($record->message)
            : Redactor::text($record->message);

        return new LogRecord($record->level, $message, $context, $record->loggerName);
    }
}
