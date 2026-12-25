<?php

declare(strict_types=1);

namespace App\Http\Inertia;

use Exception;
use Nette\Assets\Asset;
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
