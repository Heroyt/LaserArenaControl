<?php

declare(strict_types=1);

namespace App\Http\Inertia;

use Exception;
use Nette\Assets\Asset;
use Nette\Assets\ScriptAsset;
use Nette\Assets\Registry;
use Nette\Assets\ViteMapper;

/**
 * The build of the Vue pages as a long-running worker serves it: the version and the asset tags come from one read of
 * Vite's manifest, read again when the file changes. Nette's mapper and registry keep the first read for the life of the
 * worker, so after a rebuild they would give the new version the files of the old build.
 */
final class ViteBuild
{
    private const string ENTRY = 'assets/js/app.ts';

    /** A copy that is never asked for an asset, so its own copies have read no manifest yet. */
    private readonly ViteMapper $unread;
    private ?ViteMapper $mapper = null;
    private ?string $version = null;

    public function __construct(Registry $registry) {
        $mapper = $registry->getMapper();
        assert($mapper instanceof ViteMapper);
        $this->unread = clone $mapper;
    }

    /**
     * Looks at the manifest again; {@see self::asset()} serves what it found. A rebuild removes the manifest and writes
     * it anew: until it can be read again, the last build read stays.
     *
     * @return string|null The version of the build, null without one
     */
    public function refresh(): ?string {
        $version = $this->hash();
        while ($this->mapper === null || $version !== $this->version) {
            if ($version === null && $this->version !== null) {
                break;
            }
            $mapper = clone $this->unread;
            if ($version !== null) {
                try {
                    $mapper->getAsset(self::ENTRY); // Reads the manifest now, not when the page is rendered
                } catch (Exception $e) { // Nette declares only AssetNotFoundException, and throws RuntimeException
                    if ($this->version === null) {
                        throw $e; // Nothing to serve instead
                    }
                    break;
                }
            }
            $this->mapper = $mapper;
            $this->version = $version;
            $version = $this->hash(); // Replaced while it was read: once more
        }
        return $this->version;
    }

    /**
     * What a page needs besides the app, to be fetched with the shell instead of after the app has run: the page's chunk
     * and what it imports, their styles, and the texts of the language. Empty without a built manifest (the dev server).
     *
     * @return array{modules: list<string>, styles: list<string>}
     */
    public function preloads(string $component, string $locale): array {
        $preloads = ['modules' => [], 'styles' => []];
        $file = $this->unread->getBasePath() . '/.vite/manifest.json';
        if ( ! is_file($file)) {
            return $preloads;
        }
        /** @var array<string, array{file: string, imports?: list<string>, css?: list<string>}>|null $manifest */
        $manifest = json_decode((string) file_get_contents($file), true);
        $app = $this->asset(self::ENTRY);
        assert($app instanceof ScriptAsset);
        $url = $app->url;
        $entry = $manifest[self::ENTRY]['file'] ?? null;
        if ($manifest === null || $entry === null || ! str_ends_with(strtok($url, '?') ?: '', $entry)) {
            return $preloads;
        }
        $base = substr($url, 0, (int) strrpos($url, $entry));

        $queue = ['assets/js/pages/' . $component . '.vue'];
        foreach (array_keys($manifest) as $key) {
            if (str_ends_with($key, '.' . $locale . '.ts')) {
                $queue[] = $key;
            }
        }
        // The app's own chunks are in the shell already (nette/assets).
        $seen = [self::ENTRY => true] + array_fill_keys($manifest[self::ENTRY]['imports'] ?? [], true);
        while (($key = array_shift($queue)) !== null) {
            if (isset($seen[$key]) || ! isset($manifest[$key])) {
                continue;
            }
            $seen[$key] = true;
            $chunk = $manifest[$key];
            $preloads['modules'][] = $base . $chunk['file'];
            foreach ($chunk['css'] ?? [] as $style) {
                $preloads['styles'][] = $base . $style;
            }
            array_push($queue, ...$chunk['imports'] ?? []);
        }
        return $preloads;
    }

    public function asset(string $reference): Asset {
        if ($this->mapper === null) {
            $this->refresh();
        }
        assert($this->mapper !== null);
        return $this->mapper->getAsset($reference);
    }

    private function hash(): ?string {
        $manifest = $this->unread->getBasePath() . '/.vite/manifest.json';
        $hash = is_file($manifest) ? hash_file('xxh128', $manifest) : false;
        return $hash === false ? null : $hash;
    }
}
