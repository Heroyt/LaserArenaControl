<?php

declare(strict_types=1);

namespace Tests\Support\Golden;

use JsonException;
use Nette\Utils\Strings;

/**
 * Removes personal data from a LaserMaxx `.game` result file, so that it can be committed as a golden-file fixture.
 *
 * Personal fields (see `Docs/lasermaxx/parts/game-and-results.md`):
 *  - `PACK` player names,
 *  - custom team names in `TEAM` / `TEAMS` (the console's default colour names stay),
 *  - free-text group titles in `GAME` / `GROUP` (the console's generated "<date> - N players" titles stay),
 *  - the `GROUP` metadata blob (`base64(deflate(deflate(json)))`) written by LAC: `pNn` player names, `pNu`
 *    LaserLiga user codes, `tNn` team names and the `groupName` (its integrity `hash` is recomputed from the fake
 *    names),
 *  - the result-link code in `PACKX` (`https://my.lasermaxx.com/<code>`).
 *
 * Everything else is left byte-identical. Replacements are deterministic: a fake value only depends on the order in
 * which the original values appear in the file, so the same original name always maps to the same fake name within
 * one file, and sanitising an already sanitised file changes nothing (idempotent).
 */
final class GameFileSanitiser
{
    public const string PLAYER_NAME_PATTERN = '/^Player \d{2,}$/';
    public const string FAKE_TEAM_NAME_PATTERN = '/^Fake team \d+$/';
    public const string USER_CODE_PATTERN = '/^\d+-FK\d{3,}$/';
    public const string RESULT_LINK_PATTERN = '#^https://my\.lasermaxx\.com/fake\d{3,}$#';
    public const string GROUP_TITLE_PATTERN = '/^(\d{4} \d{2} \d{2} - \d{2} \d{2} - \d+ players|\d{14}|Fake group)?$/';

    private const string TAG_PATTERN = '/([A-Z]+)\{([^{}]*)\}#/';
    private const string RESULT_LINK_PREFIX = 'https://my.lasermaxx.com/';
    private const string DEFAULT_TEAM_NAME_PATTERN = '/^(red|green|blue|pink|purple|yellow|ocean|cerveny|zeleny|modry|ruzovy|fialovy|zluty|oceanovy) (team|tym)$/';

    /** @var array<string,string> original player name => fake name */
    private array $names = [];
    /** @var array<int,string> vest number => fake name */
    private array $vestNames = [];
    /** @var array<string,string> original team name => fake name */
    private array $teams = [];
    /** @var array<int,string> team colour => fake team name (custom names only) */
    private array $colorTeams = [];
    /** @var array<string,string> original user code => fake code */
    private array $codes = [];
    /** @var array<string,string> original result link code => fake link */
    private array $links = [];

    /**
     * @param  string  $contents  Raw bytes of a `.game` file (single-byte ANSI, not necessarily valid UTF-8)
     * @return string The same file without personal data
     */
    public function sanitise(string $contents): string {
        $this->names = $this->vestNames = $this->teams = $this->colorTeams = $this->codes = $this->links = [];

        // The first pass registers the player names in their file order, so that fake names follow the vest order
        // and the metadata (which may come first in the file) maps to the very same fake names.
        $modeName = '';
        $originalNames = [];
        $this->eachTag($contents, function (string $tag, array $args) use (&$modeName, &$originalNames): void {
            if ($tag === 'STYLE') {
                $modeName = $args[0] ?? '';
            }
            if ($tag === 'PACK' && isset($args[1])) {
                $vest = (int) $args[0];
                $name = substr($args[1], 0, 15);
                $originalNames[$vest] = $name;
                $this->vestNames[$vest] = $this->fakePlayerName($name);
            }
            if ($tag === 'TEAM' && isset($args[1]) && ! $this->isDefaultTeamName($args[1]) && $args[1] !== '') {
                $this->colorTeams[(int) $args[0]] = $this->fakeTeamName($args[1]);
            }
        });

        return (string) preg_replace_callback(
            self::TAG_PATTERN,
            function (array $match) use ($modeName, $originalNames): string {
                [$whole, $tag, $rawArgs] = $match;
                $args = explode(',', $rawArgs);
                $changed = $this->sanitiseTag($tag, $args, $modeName, $originalNames);
                return $changed ? $tag . '{' . implode(',', $args) . '}#' : $whole;
            },
            $contents,
        );
    }

    /**
     * @param  string[]  $args
     * @param  array<int,string>  $originalNames
     * @return bool Whether any argument changed
     */
    private function sanitiseTag(string $tag, array &$args, string $modeName, array $originalNames): bool {
        switch ($tag) {
            case 'PACK':
                return $this->replaceArg($args, 1, fn (string $name) => $this->fakePlayerName(substr($name, 0, 15)));
            case 'TEAM':
            case 'TEAMS':
                return $this->replaceArg($args, 1, $this->fakeTeamName(...));
            case 'GAME':
                return $this->replaceArg($args, 1, $this->fakeGroupTitle(...));
            case 'GROUP':
                $title = $this->replaceArg($args, 0, $this->fakeGroupTitle(...));
                $meta = $this->replaceArg(
                    $args,
                    1,
                    fn (string $meta) => $this->sanitiseMetadata($meta, $modeName, $originalNames),
                );
                return $title || $meta;
            case 'PACKX':
                return $this->replaceArg($args, 6, $this->fakeResultLink(...));
            default:
                return false;
        }
    }

    /**
     * Names and codes that are still real, i.e. do not look like output of {@see self::sanitise()}.
     *
     * Reads the file with its own, independent patterns: a fixture is clean only if each personal field matches the
     * fake patterns. This is what the fixtures test asserts.
     *
     * @return string[] Human-readable findings, empty when the file is clean
     */
    public function findPersonalData(string $contents): array {
        $findings = [];
        $this->eachTag($contents, function (string $tag, array $args) use (&$findings): void {
            $check = function (string $field, string $value, string $pattern) use (&$findings, $tag): void {
                if (preg_match($pattern, $value) !== 1) {
                    $findings[] = $tag . ' ' . $field . ': "' . $value . '"';
                }
            };
            switch ($tag) {
                case 'PACK':
                    if (($args[1] ?? '') !== '') {
                        $check('name', $args[1], self::PLAYER_NAME_PATTERN);
                    }
                    break;
                case 'TEAM':
                case 'TEAMS':
                    if (($args[1] ?? '') !== '') {
                        $this->checkTeamName($args[1], $findings, $tag . ' name');
                    }
                    break;
                case 'GAME':
                    $check('title', $args[1] ?? '', self::GROUP_TITLE_PATTERN);
                    break;
                case 'GROUP':
                    $check('title', $args[0] ?? '', self::GROUP_TITLE_PATTERN);
                    $decoded = $this->decodeMetadata($args[1] ?? '');
                    foreach ($decoded['data'] ?? [] as $key => $value) {
                        if (preg_match('/^p\d+n$/', (string) $key) === 1) {
                            $check('meta ' . $key, (string) $value, self::PLAYER_NAME_PATTERN);
                        } elseif (preg_match('/^p\d+u$/', (string) $key) === 1) {
                            $check('meta ' . $key, (string) $value, self::USER_CODE_PATTERN);
                        } elseif (preg_match('/^t\d+n$/', (string) $key) === 1) {
                            $this->checkTeamName((string) $value, $findings, $tag . ' meta ' . $key);
                        } elseif ((string) $key === 'groupName') {
                            $check('meta ' . $key, (string) $value, self::GROUP_TITLE_PATTERN);
                        }
                    }
                    break;
                case 'PACKX':
                    if (($args[6] ?? '') !== '') {
                        $check('link', $args[6], self::RESULT_LINK_PATTERN);
                    }
                    break;
            }
        });
        return $findings;
    }

    /**
     * @param  callable(string,list<string>):void  $callback
     */
    private function eachTag(string $contents, callable $callback): void {
        if (preg_match_all(self::TAG_PATTERN, $contents, $matches, PREG_SET_ORDER) < 1) {
            return;
        }
        foreach ($matches as $match) {
            $callback($match[1], array_map('trim', explode(',', $match[2])));
        }
    }

    /**
     * Replace one comma separated argument with the callback result, keeping the whitespace around it.
     *
     * @param  string[]  $args
     * @param  callable(string):string  $replace
     * @return bool Whether the argument changed
     */
    private function replaceArg(array &$args, int $index, callable $replace): bool {
        if ( ! isset($args[$index])) {
            return false;
        }
        if ( ! preg_match('/^(\s*)(.*?)(\s*)$/s', $args[$index], $parts)) {
            return false;
        }
        [, $before, $value, $after] = $parts;
        if ($value === '') {
            return false;
        }
        $new = $replace($value);
        if ($new === $value) {
            return false;
        }
        $args[$index] = $before . $new . $after;
        return true;
    }

    private function fakePlayerName(string $name): string {
        if ($name === '') {
            return '';
        }
        return $this->names[$name] ??= sprintf('Player %02d', count($this->names) + 1);
    }

    private function isDefaultTeamName(string $name): bool {
        if ( ! mb_check_encoding($name, 'UTF-8')) {
            return false;
        }
        return preg_match(self::DEFAULT_TEAM_NAME_PATTERN, strtolower(Strings::toAscii($name))) === 1;
    }

    /**
     * @param  string[]  $findings
     */
    private function checkTeamName(string $name, array &$findings, string $label): void {
        if ( ! $this->isDefaultTeamName($name) && preg_match(self::FAKE_TEAM_NAME_PATTERN, $name) !== 1) {
            $findings[] = $label . ': "' . $name . '"';
        }
    }

    private function fakeTeamName(string $name): string {
        if ($this->isDefaultTeamName($name)) {
            return $name;
        }
        return $this->teams[$name] ??= 'Fake team ' . (count($this->teams) + 1);
    }

    private function fakeGroupTitle(string $title): string {
        if (preg_match(self::GROUP_TITLE_PATTERN, $title) === 1) {
            return $title;
        }
        return 'Fake group';
    }

    private function fakeResultLink(string $link): string {
        if ( ! str_starts_with($link, self::RESULT_LINK_PREFIX)) {
            return $link;
        }
        $code = substr($link, strlen(self::RESULT_LINK_PREFIX));
        return $this->links[$code] ??= self::RESULT_LINK_PREFIX . sprintf('fake%03d', count($this->links) + 1);
    }

    private function fakeUserCode(string $code): string {
        // "<arena id>-<5 chars>": the arena prefix is not personal
        $prefix = str_contains($code, '-') ? substr($code, 0, (int) strpos($code, '-')) : '1';
        return $this->codes[$code] ??= $prefix . '-' . sprintf('FK%03d', count($this->codes) + 1);
    }

    /**
     * @param  array<int,string>  $originalNames  Vest => original (trimmed, cut to 15 chars) PACK name
     */
    private function sanitiseMetadata(string $meta, string $modeName, array $originalNames): string {
        $decoded = $this->decodeMetadata($meta);
        if ($decoded === null) {
            return $meta;
        }
        $data = $decoded['data'];
        $changed = false;
        foreach ($data as $key => $value) {
            if ( ! is_string($value) || $value === '') {
                continue;
            }
            $key = (string) $key;
            if (preg_match('/^p(\d+)n$/', $key, $m) === 1) {
                $vest = (int) $m[1];
                $new = $this->vestNames[$vest] ?? $this->fakePlayerName($value);
            } elseif (preg_match('/^p\d+u$/', $key) === 1) {
                $new = $this->fakeUserCode($value);
            } elseif (preg_match('/^t(\d+)n$/', $key, $m) === 1) {
                // The console file has the ASCII name of the team, the metadata the same name in UTF-8
                $new = $this->isDefaultTeamName($value)
                    ? $value
                    : $this->colorTeams[(int) $m[1]] ?? $this->fakeTeamName($value);
            } elseif ($key === 'groupName') {
                $new = $this->fakeGroupTitle($value);
            } else {
                continue;
            }
            if ($new !== $value) {
                $data[$key] = $new;
                $changed = true;
            }
        }
        if ( ! $changed) {
            return $meta;
        }

        // The hash lets the parser trust the metadata: keep it valid if (and only if) it was valid before.
        if (isset($data['hash']) && $data['hash'] === $this->metaHash($modeName, $originalNames)) {
            $data['hash'] = $this->metaHash($modeName, $this->vestNames);
        }

        try {
            $json = json_encode($data, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $meta;
        }
        for ($i = 0; $i < $decoded['layers']; $i++) {
            $json = (string) gzdeflate($json, 9);
        }
        return base64_encode($json);
    }

    /**
     * Same formula as `Lsr\Lg\Results\WithMetadata::validateMetadata()`.
     *
     * @param  array<int,string>  $names  Vest => PACK name
     */
    private function metaHash(string $modeName, array $names): string {
        ksort($names);
        $players = [];
        foreach ($names as $vest => $name) {
            $players[] = $vest . '-' . $name;
        }
        return md5(strtolower($modeName) . ';' . implode(';', $players));
    }

    /**
     * LAC writes `base64(deflate(deflate(json)))`; older loads wrote fewer layers (down to plain base64 JSON).
     *
     * @return array{data:array<string,mixed>,layers:int}|null null when the value is not metadata at all
     */
    private function decodeMetadata(string $encoded): ?array {
        $encoded = trim($encoded);
        if ($encoded === '' || preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $encoded) !== 1) {
            return null;
        }
        $bytes = base64_decode($encoded, true);
        if ($bytes === false) {
            return null;
        }
        for ($layers = 0; $layers <= 2; $layers++) {
            if ($layers > 0) {
                $bytes = @gzinflate($bytes);
                if ($bytes === false) {
                    return null;
                }
            }
            try {
                $data = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }
            if (is_array($data)) {
                return ['data' => $data, 'layers' => $layers];
            }
        }
        return null;
    }
}
