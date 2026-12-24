<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Helpers\Gender;

/**
 * Mostly stolen from granam/czech-vocative
 *
 * @link https://github.com/granam/czech-vocative
 */
class NameInflectionService
{
    public const array CASES = [
        1 => 'nominative',
        2 => 'genitive',
        3 => 'dative',
        4 => 'accusative',
        5 => 'vocative',
        6 => 'locative',
        7 => 'instrumental',
    ];
    public const array INFLECTION_LANGUAGES = ['cs'];
    /** @var array<string,array{1?:string,2?:string,3?:string,4?:string,5?:string,6?:string,7?:string}> */
    private static array $memory = [];
    /** @var array{m:string[],f:string[],o:string[]}[] */
    private static array $suffixes = [
        1 => ['m' => [], 'f' => [], 'o' => []],
        2 => ['m' => [], 'f' => [], 'o' => []],
        3 => ['m' => [], 'f' => [], 'o' => []],
        4 => ['m' => [], 'f' => [], 'o' => []],
        5 => ['m' => [], 'f' => [], 'o' => []],
        6 => ['m' => [], 'f' => [], 'o' => []],
        7 => ['m' => [], 'f' => [], 'o' => []],
    ];
    private static bool $checkedLang;

    public static function nominative(string $name): string {
        return $name;
    }

    public static function genitive(string $name): string {
        return self::transform($name, 2);
    }

    /**
     * The 2nd case where Czech leaves no doubt about it (the notices of the live screen): a single word ending in -a
     * (also a man's, "Honza" → "Honzy"), -ie, -ice, -ík, -ák or a diminutive -ek. For any other name null, so that the
     * caller words its sentence without the case. In another language the name stays as it is.
     *
     * The endings of {@see self::genitive()} are not used: they leave men's names in -a alone and decline only the last
     * word of a name.
     */
    public static function czechGenitive(string $name): ?string {
        if (App::getInstance()->translations->getLangId() !== 'cs') {
            return $name;
        }
        $name = trim($name);
        if (preg_match('/^\p{L}{3,}$/u', $name) !== 1) {
            return null;
        }
        $lower = mb_strtolower($name);
        $soft = ['ď' => 'd', 'ť' => 't', 'ň' => 'n'];
        // How many letters of the end give way, and to what.
        [$cut, $ending] = match (true) {
            preg_match('/(ie|ice)$/u', $lower) === 1       => [0, ''],
            preg_match('/[ďťň]a$/u', $lower) === 1         => [2, $soft[mb_substr($lower, -2, 1)] . 'i'],
            preg_match('/[žšřčcj]a$/u', $lower) === 1      => [1, 'i'],
            preg_match('/[bdfghklmnprstvxz]a$/u', $lower) === 1 => [1, 'y'],
            preg_match('/[íá]k$/u', $lower) === 1          => [0, 'a'],
            preg_match('/[čšžsz]ek$/u', $lower) === 1      => [2, 'ka'],
            default                                        => [null, ''],
        };
        if ($cut === null) {
            return null;
        }
        // A name written in capitals gets its ending in capitals.
        if ($name === mb_strtoupper($name)) {
            $ending = mb_strtoupper($ending);
        }
        return mb_substr($name, 0, mb_strlen($name) - $cut) . $ending;
    }

    /**
     * @param  string  $name
     * @param  int<1,7>  $case
     *
     * @return string
     */
    private static function transform(string $name, int $case): string {
        $name = trim($name);
        // Without the Czech endings a name stays as it is written, with its number.
        if ( ! self::checkLang()) {
            return $name;
        }
        $memoryKey = $name;

        $isUppercase = preg_match('/^[^a-z\d_\s\-]*$/', $name) > 0;

        // Remove numbers from the end
        preg_match('/^(.*[^\d_\-\s])([_\-\s]*\d+)?$/', $name, $matches);
        $name = $matches[1] ?? '';
        $numbers = $matches[2] ?? '';

        if (str_ends_with($name, ' ')) {
            $numbers = ' ' . $numbers;
            $name = trim($name);
        }

        // Use cached results
        if ( ! isset(self::$memory[$memoryKey])) {
            self::$memory[$memoryKey] = [];
        }
        if (isset(self::$memory[$memoryKey][$case])) {
            return self::$memory[$memoryKey][$case];
        }
        $key = mb_strtolower($name, 'UTF-8');
        $gender = GenderService::rankWord($name);

        [$match, $suffix] = self::getMatchingSuffix($key, self::getSuffixes($gender, $case));

        if ($match) {
            $name = mb_substr($name, 0, -1 * mb_strlen($match));
        }
        $name .= $suffix . $numbers;
        if ($isUppercase) {
            $name = mb_strtoupper($name);
        }
        self::$memory[$memoryKey][$case] = $name;
        return $name;
    }

    private static function checkLang(): bool {
        if (isset(self::$checkedLang)) {
            return self::$checkedLang;
        }
        self::$checkedLang = in_array(App::getShortLanguageCode(), self::INFLECTION_LANGUAGES, true);
        return self::$checkedLang;
    }

    /**
     * @param  string  $name
     * @param  array<string,string>  $suffixes
     *
     * @return array{0:string,1:string}
     */
    private static function getMatchingSuffix(string $name, array $suffixes): array {
        // it is important(!) to try suffixes from longest to shortest
        foreach (range(mb_strlen($name), 1) as $length) {
            $suffix = mb_substr($name, -1 * $length);
            if (array_key_exists($suffix, $suffixes)) {
                return [$suffix, $suffixes[$suffix]];
            }
        }

        return ['', $suffixes[''] ?? ''];
    }

    /**
     * @param  Gender  $gender
     * @param  int<1,7>  $case
     *
     * @return array<string,string>
     */
    private static function getSuffixes(Gender $gender, int $case): array {
        if (empty(self::$suffixes[$case][$gender->value])) {
            $file = ROOT . 'include/data/' . $gender->value . '_' . self::CASES[$case] . '_suffixes.txt';
            if ( ! file_exists($file)) {
                self::$suffixes[$case][$gender->value] = [];
                return [];
            }
            $contents = file_get_contents($file);
            self::$suffixes[$case][$gender->value] = $contents === false ?
              [] :
              unserialize(
                  $contents,
                  ['allowed_classes' => false],
              );
        }
        return self::$suffixes[$case][$gender->value];
    }

    public static function dative(string $name): string {
        return self::transform($name, 3);
    }

    public static function accusative(string $name): string {
        return self::transform($name, 4);
    }

    public static function vocative(string $name): string {
        return self::transform($name, 5);
    }

    public static function locative(string $name): string {
        return self::transform($name, 6);
    }

    public static function instrumental(string $name): string {
        return self::transform($name, 7);
    }
}
