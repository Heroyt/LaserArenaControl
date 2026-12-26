<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Core\Telemetry\LogRedactionFilter;
use Lsr\Logging\Formatter\LegacyFormatter;
use Lsr\Logging\Interface\LogFormatterInterface;
use Lsr\Logging\LogLevel;

/**
 * The one rule for credentials in what the application writes down: every line of its log files (this class is their
 * formatter, {@see MaskedLogger}) and every error report of Tracy ({@see self::isSensitive()}). A key or a token keeps
 * its first {@see self::KEPT} characters, so a wrong one can still be told apart; a password keeps nothing.
 *
 * The central export needs no masking: {@see LogRedactionFilter} never lets free text out.
 */
final readonly class CredentialMask implements LogFormatterInterface
{
    private const int KEPT = 4;
    private const string HIDDEN = '***';

    /** The names of the query, form and JSON fields that hold a credential */
    private const string NAME = '[\w.-]*(?:token|secret|passw(?:or)?d|api[_-]?key)[\w.-]*';

    public function __construct(private LogFormatterInterface $formatter = new LegacyFormatter()) {
    }

    public function format(string|LogLevel $level, string $message, mixed $context = null): string {
        $line = self::mask($this->formatter->format($level, $message, $context));
        return $line === '' ? self::HIDDEN : $line;
    }

    public static function mask(string $text): string {
        $keep = static fn (array $m): string => $m[1] . self::keep($m[2]);

        return preg_replace_callback_array(
            [
                // Headers of an HTTP message, the scheme stays
                '~^((?:(?:Proxy-)?Authorization|X-Device-Token|X-Api-Key|X-Auth-Token):[ \t]*(?:(?:Bearer|Basic|Token)[ \t]+)?)([^\r\n]+)~mi' => $keep,
                '~^(Cookie:)([^\r\n]+)~mi' => static fn (array $m): string => $m[1] . self::hide($m[2], 'Cookie'),
                '~^(Set-Cookie:[^=\r\n]*=)([^;\r\n]+)~mi' => $keep,
                // A bearer token anywhere else: a dumped header array, an echoed request
                '~\b(Bearer[ \t]+)([A-Za-z0-9._\~+/=-]{8,})~i' => $keep,
                // JSON fields, a string or a list of strings (headers), also of JSON that is itself a string in JSON
                '~("(?<name>(?:proxy-)?authorization|(?:set-)?cookie|' . self::NAME . ')\\\\*+"\s*+:\s*+)'
                . '(\[(?:\s*+' . self::jsonString('item') . '\s*+,?+)*+|' . self::jsonString('one') . ')~i' => static fn (
                    array $m,
                ): string => $m[1] . preg_replace_callback(
                    '~' . self::jsonString('s') . '~',
                    static fn (array $s): string => $s['sb'] . '"' . self::hide($s['sv'], $m['name']) . $s['se'],
                    $m[3],
                ),
                // `name=value` wherever it is: a query, a form body, a sentence, a connection string
                '~((?<![\w.-])(' . self::NAME . ')=(\\\\*+["\']))((?:(?!\3)[^\r\n])++)~i' => static fn (
                    array $m,
                ): string => $m[1] . self::keep($m[4], $m[2]),
                '~((?<![\w.-])(' . self::NAME . '|(?<=[?&])key)=)([^&\s"\'<>\\\\]++)~i' => static fn (
                    array $m,
                ): string => $m[1] . self::keep($m[3], $m[2]),
                // The settings table in SQL: `VALUES ('liga_api_key', '<serialized value>')`
                '~(api[_-]?key\\\\*[\'"]\s*,\s*(?:_binary)?\\\\*[\'"])((?:[^\'"\\\\]++|\\\\.)++)~i' => $keep,
                // Credentials in a URL
                '~(://[^/\s:@"\']++:)[^/\s@"\']++(?=@)~' => static fn (array $m): string => $m[1] . self::HIDDEN,
            ],
            $text,
        ) ?? 'A log line was left out: the credential mask failed on it.';
    }

    /**
     * The pattern of one JSON string at any depth of escaping, with the parts `<$name>b` (the backslashes before its
     * opening quote), `<$name>v` (the value) and `<$name>e` (its end, absent when the string is cut).
     *
     * With `n` backslashes before the opening quote, a quote belongs to the value only after `2n+1` of them (plus any
     * multiple of `2n+2`, the literal backslashes of the value). Every other quote ends the string, after the literal
     * backslashes the value may end with.
     */
    private static function jsonString(string $name): string {
        $n = '\k<' . $name . 'b>';
        $literal = '(?:' . $n . $n . '\\\\\\\\)*+';

        return '(?<' . $name . 'b>\\\\*+)"'
            . '(?<' . $name . 'v>(?:[^"\\\\\r\n]++|' . $literal . $n . $n . '\\\\"|\\\\++(?!["\\\\\r\n]))*+)'
            . '(?<' . $name . 'e>(?:' . $literal . $n . '")?+)';
    }

    /**
     * What is written of the value of a field or a header with a telling name.
     */
    private static function hide(string $value, string $name): string {
        $name = strtolower($name);
        if (str_ends_with($name, 'cookie')) {
            // Every cookie of a request; of a set cookie the rest are its attributes
            return (string) preg_replace_callback(
                '~(=)([^;\s]++)~',
                static fn (array $m): string => $m[1] . self::keep($m[2]),
                $value,
                $name === 'set-cookie' ? 1 : -1,
            );
        }
        if (str_ends_with($name, 'authorization') && preg_match('~^((?:Bearer|Basic|Token) )(.*)$~is', $value, $m) === 1) {
            return $m[1] . self::keep($m[2]);
        }
        return self::keep($value, $name);
    }

    /**
     * For the scrubber of Tracy: whether an error report hides a value, by its name or by what it holds.
     */
    public static function isSensitive(string $key, mixed $value): bool {
        return preg_match('~passw|pwd|^pass$|secret|token|credential|cookie|authorization|api[_-]?key|_key$|sess(?:ion)?_?id~i', $key) === 1
            || (is_string($value) && self::mask($value) !== $value);
    }

    private static function keep(string $value, string $name = ''): string {
        if ($value === '') {
            return '';
        }
        return strlen($value) > self::KEPT && stripos($name, 'passw') === false
            ? substr($value, 0, self::KEPT) . self::HIDDEN
            : self::HIDDEN;
    }
}
