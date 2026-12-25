<?php

declare(strict_types=1);

namespace App\Core;

/**
 * The release the application was built as: `build.json`, written into the production image. A development checkout
 * has none.
 */
final readonly class BuildInfo
{
    public const string FILE = 'build.json';

    public function __construct(
        public string $version,
        public string $revision,
        public string $built,
    ) {
    }

    /**
     * The build this process runs, null without `build.json`. Read once: the file is part of the image.
     */
    public static function current(): ?self {
        static $build = false;
        if ($build === false) {
            $build = self::fromFile(ROOT . self::FILE);
        }
        return $build;
    }

    public static function fromFile(string $file): ?self {
        $content = is_file($file) ? file_get_contents($file) : false;
        $data = $content === false ? null : json_decode($content, true);
        if ( ! is_array($data) || ! is_string($data['version'] ?? null) || $data['version'] === '') {
            return null;
        }
        return new self(
            $data['version'],
            is_string($data['revision'] ?? null) ? $data['revision'] : '',
            is_string($data['built'] ?? null) ? $data['built'] : '',
        );
    }

    /**
     * The running version as the pages show it: the release and the commit it was built from.
     */
    public static function label(?self $build = null): string {
        $build ??= self::current();
        if ($build === null) {
            return 'dev';
        }
        return $build->revision === '' ? $build->version : $build->version . ' (' . substr($build->revision, 0, 8) . ')';
    }

    /**
     * A number that differs between builds, for the `?v=` of asset URLs.
     */
    public function cacheVersion(): int {
        return crc32($this->version . '|' . $this->revision . '|' . $this->built);
    }
}
