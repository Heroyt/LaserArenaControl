<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\Verify\NotNullColumns;
use Nette\Neon\Neon;
use RuntimeException;

/**
 * The NOT NULL columns of the unified schema, read from the package's `migrations.neon`, so the verification of the
 * migration counts the NULLs the legacy rows hold in them (D-92). The ids and the `system` discriminator are left out.
 */
final class UnifiedNotNullColumns
{
    /** The tables that hold what a part of a legacy game is read from; `_` at the end stands for the system */
    private const array PARTS = [
        'game'   => ['games', 'game_settings_'],
        'team'   => ['game_teams'],
        'player' => ['game_players', 'game_player_stats_'],
    ];

    public static function fromNeon(string $file): NotNullColumns {
        $data = Neon::decodeFile($file);
        if ( ! is_array($data) || ! is_array($data['tables'] ?? null)) {
            throw new RuntimeException('No tables in ' . $file);
        }
        /** @var array<string, array{definition?: string}> $tables */
        $tables = $data['tables'];

        $result = [];
        foreach (System::cases() as $system) {
            $result[$system->value] = [
                'game'   => self::columns($tables, $system, self::PARTS['game']),
                'team'   => self::columns($tables, $system, self::PARTS['team']),
                'player' => self::columns($tables, $system, self::PARTS['player']),
            ];
        }

        return new NotNullColumns($result);
    }

    /**
     * @param array<string, array{definition?: string}> $tables
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function columns(array $tables, System $system, array $names): array {
        $columns = [];
        foreach ($names as $table) {
            $name = str_ends_with($table, '_') ? $table . $system->value : $table;
            foreach (explode("\n", $tables[$name]['definition'] ?? '') as $line) {
                if (
                    preg_match('/^\s*`(\w+)`\s.*\bNOT NULL\b/', $line, $match) === 1
                    && ! str_contains($line, 'AUTO_INCREMENT') && $match[1] !== 'system'
                ) {
                    $columns[$match[1]] = $match[1];
                }
            }
        }

        return array_values($columns);
    }
}
