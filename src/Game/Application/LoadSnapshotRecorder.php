<?php

declare(strict_types=1);

namespace App\Game\Application;

use App\Game\Infrastructure\DibiLoadSnapshots;
use App\Game\Infrastructure\DibiModeCatalogue;
use App\Game\Infrastructure\LegacyModeMappingFile;
use App\Models\SystemType;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\LegacyModeMapping;
use Lsr\LgDomain\Mode\ModeResolver;
use Lsr\LgDomain\Mode\Setting\StandardSettings;
use Lsr\Logging\Logger;
use Throwable;

/**
 * Keeps the settings of a loaded game (D-119, D-120), when switched on (`LAC_MODE_SNAPSHOT`, off by default).
 *
 * The legacy load names a legacy mode. Only a mode the approved mapping file names, and the catalogue holds, gets a
 * snapshot: the settings of that catalogue mode and preset. The console is not sent those settings yet. Nothing here
 * ever stops or changes a load: a failure is logged.
 */
final class LoadSnapshotRecorder
{
    private ?LegacyModeMapping $mapping = null;

    public function __construct(
        private readonly DibiModeCatalogue $catalogue,
        private readonly DibiLoadSnapshots $loads,
        private readonly Logger            $logger,
        private readonly bool              $enabled = false,
        private readonly string            $mappingFile = '',
    ) {
    }

    /**
     * The id of a load, from the meta data the load file carries and the result file gives back.
     *
     * @param array<string, mixed> $meta
     */
    public static function loadId(array $meta): ?string {
        $hash = $meta['hash'] ?? null;
        $time = $meta['loadTime'] ?? null;

        return is_string($hash) && $hash !== '' && is_numeric($time) ? $hash . '-' . (int) $time : null;
    }

    /**
     * @param array<string, mixed> $meta The meta data of the load file
     */
    public function record(SystemType $systemType, array $meta, ?int $legacyModeId): void {
        if ( ! $this->enabled || $this->mappingFile === '') {
            return;
        }
        try {
            $loadId = self::loadId($meta);
            $title = $meta['mode'] ?? null;
            if ($loadId === null) {
                return;
            }
            $system = System::from($systemType->value);
            $this->mapping ??= LegacyModeMappingFile::load($this->mappingFile);
            $match = $this->mapping->resolve($system, is_string($title) ? $title : null, $legacyModeId);
            if ($match === null) {
                return;
            }
            $mode = $this->catalogue->byCode($match->modeCode);
            if ($mode === null) {
                $this->logger->warning('The mapped mode is not in the catalogue.', ['mode' => $match->modeCode]);
                return;
            }
            $resolved = new ModeResolver(StandardSettings::schema())
                ->resolve($mode, $system, $match->presetCode, layout: $this->catalogue->layout());
            $this->loads->record($loadId, $resolved->snapshot());
        } catch (Throwable $e) {
            $this->logger->warning('The snapshot of a load was not stored.', ['exception' => $e]);
        }
    }
}
