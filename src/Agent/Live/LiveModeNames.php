<?php

declare(strict_types=1);

namespace App\Agent\Live;

use App\GameModels\Game\GameModes\AbstractMode;
use Lsr\Db\DB;

/**
 * The name of a game mode for the code the console reports (`01-T-DM-10-BM`), as the results show it. The queries are
 * cached until a mode is edited, so a game reads the database once.
 */
readonly class LiveModeNames
{
    /**
     * The translated name of the mode, or the code itself when no mode is known by it.
     */
    public function name(string $code): string {
        $tags = [AbstractMode::TABLE, AbstractMode::TABLE . '/query'];
        $modes = DB::select(AbstractMode::TABLE, 'id_mode, name, alias, load_name')->cacheTags(...$tags)->fetchAll();
        $sysNames = DB::select('vModesNames', 'id_mode, sysName')->cacheTags(...$tags)->fetchAll();

        $names = [];
        $loadNames = [];
        foreach ($modes as $mode) {
            $name = (string) (empty($mode->alias) ? $mode->name : $mode->alias);
            $names[(int) $mode->id_mode] = $name;
            if ( ! empty($mode->load_name)) {
                $loadNames[(string) $mode->load_name] = $name;
            }
        }
        $parts = [];
        foreach ($sysNames as $row) {
            if ( ! empty($row->sysName) && isset($names[(int) $row->id_mode])) {
                $parts[(string) $row->sysName] = $names[(int) $row->id_mode];
            }
        }

        $name = self::match($code, $loadNames, $parts);
        return $name === null ? $code : lang($name, domain: 'gameModes');
    }

    /**
     * The longest load name the code begins with, the rest being the suffixes of variations; else, as the import of a
     * result file does, the longest system name the code contains. Letter case does not matter.
     *
     * @param array<array-key, string> $loadNames Mode names by load name
     * @param array<array-key, string> $sysNames Mode names by system name
     */
    public static function match(string $code, array $loadNames, array $sysNames): ?string {
        $found = null;
        $length = 0;
        foreach ($loadNames as $loadName => $name) {
            $loadName = (string) $loadName;
            $size = strlen($loadName);
            if (
                $size > $length && strncasecmp($code, $loadName, $size) === 0
                && (strlen($code) === $size || $code[$size] === '-')
            ) {
                $found = $name;
                $length = $size;
            }
        }
        if ($found !== null) {
            return $found;
        }
        foreach ($sysNames as $sysName => $name) {
            $sysName = (string) $sysName;
            if (strlen($sysName) > $length && stripos($code, $sysName) !== false) {
                $found = $name;
                $length = strlen($sysName);
            }
        }
        return $found;
    }
}
