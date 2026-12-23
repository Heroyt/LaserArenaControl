<?php

declare(strict_types=1);

namespace App\Core\Telemetry;

/**
 * Removes what must not leave the arena from the free text that telemetry exports (log messages, exception messages
 * and stack traces): SQL statements, quoted values (SQL parameters, names), e-mail addresses, IP addresses, URL query
 * strings and credentials, player codes and long tokens.
 */
final class Redactor
{
    private const int MAX_LENGTH = 2000;

    public static function text(string $text): string {
        $patterns = [
            // A statement and everything after it
            '/\b(?:SELECT\s.+?\sFROM|INSERT\s+(?:IGNORE\s+)?INTO|UPDATE\s+\S+\s+SET|DELETE\s+FROM|REPLACE\s+INTO)\b.*/is' => '[sql]',
            // Credentials of an address: `scheme://user:password@host`
            '~\b([a-z][a-z0-9+.-]*://)[^/\s"\'@]+@~i'                                        => '$1[user]@',
            '/[\p{L}\p{N}._%+-]+@[\p{L}\p{N}.-]+\.\p{L}{2,}/u'                              => '[email]',
            '/(https?:\/\/[^\s?#"\']+)[?#][^\s"\']*/i'                                      => '$1?[query]',
            // The query of an address without a scheme: `/path?a=b`, `host/path?a=b`
            '~\?[\w.\[\]%-]+=[^\s"\']*~'                                                    => '?[query]',
            '/\b(?:\d{1,3}\.){3}\d{1,3}\b/'                                                 => '[ip]',
            // IPv6, written in full or shortened with `::` (a time of day and `Class::method` are neither)
            '/(?<![\w:])(?:[0-9a-f]{0,4}:){3,7}[0-9a-f]{0,4}(?![\w:])/i'                    => '[ip]',
            '/(?<![\w:])(?=[0-9a-f:]*\d)[0-9a-f]{1,4}::[0-9a-f]{1,4}(?![\w:])/i'            => '[ip]',
            // Player codes: `<arena>-<five characters>`
            '/\b\d+-[A-Z\d]{5}\b/'                                                          => '[code]',
            '/\b(Bearer|Basic)\s+\S+/i'                                                     => '$1 [token]',
            // Quoted values: 'x', "x" (escaped quotes included)
            '/\'(?:[^\'\\\\]|\\\\.)*\'/s'                                                   => "'?'",
            '/"(?:[^"\\\\]|\\\\.)*"/s'                                                      => '"?"',
            // Tokens, hashes and session IDs: long runs of letters and digits that hold a digit
            '/\b(?=[A-Za-z0-9_-]*\d)[A-Za-z0-9_-]{24,}\b/'                                  => '[token]',
        ];
        $redacted = preg_replace(array_keys($patterns), array_values($patterns), $text);
        if ($redacted === null) {
            // Invalid UTF-8 or a backtracking limit: nothing is safer than the original
            return '[unreadable]';
        }
        return mb_strcut($redacted, 0, self::MAX_LENGTH);
    }

    /**
     * A stack trace in the format of OpenTelemetry (header lines `Class: message`, frames `at …`) or of PHP
     * (`#0 file(12): call(args)`): frames stay without arguments, headers without the message.
     */
    public static function stackTrace(string $trace): string {
        $lines = [];
        foreach (explode("\n", $trace) as $line) {
            if (preg_match('/^\s*(?:at |\.\.\. \d+ more$)/', $line) === 1) {
                $lines[] = $line;
            } elseif (preg_match('/^(#\d+ (?:\{main}|.*?(?:\(\d+\)|\[internal function]): [^(]*))/', $line, $frame) === 1) {
                $lines[] = str_ends_with($frame[1], '{main}') ? $frame[1] : $frame[1] . '()';
            } elseif (preg_match('/^(Caused by: )?\[?([A-Za-z_\\\\][A-Za-z0-9_\\\\.]*)(?::|$)/', $line, $header) === 1
                && ($lines === [] || $header[1] !== '')) {
                $lines[] = $header[1] . $header[2];
            }
        }
        return implode("\n", $lines);
    }
}
