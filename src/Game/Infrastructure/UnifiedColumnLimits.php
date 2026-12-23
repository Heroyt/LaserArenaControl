<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use JsonException;
use Lsr\LgDomain\Game\Game;
use Nette\Neon\Neon;
use RuntimeException;

/**
 * What the numeric and text columns of the unified game tables can hold, read from their definitions. A legacy game
 * with a value that does not fit is named and left out, by the dry run as by a writing run.
 */
final class UnifiedColumnLimits
{
    private const array INTEGER_BITS = ['tinyint' => 8, 'smallint' => 16, 'mediumint' => 24, 'int' => 32];

    /**
     * @param array<string, array<string, array{float, float}|int>> $limits By table and column: the range of a number,
     *                                                                     or the length of a text
     */
    private function __construct(private readonly array $limits) {
    }

    public static function fromNeon(string $path): self {
        $definition = Neon::decodeFile($path);
        if ( ! is_array($definition) || ! is_array($definition['tables'] ?? null)) {
            throw new RuntimeException('No tables in ' . $path);
        }

        $limits = [];
        foreach ($definition['tables'] as $table => $spec) {
            $sql = is_array($spec) && is_string($spec['definition'] ?? null) ? $spec['definition'] : '';
            preg_match_all(
                '/^\s*`(\w+)`\s+(tinyint|smallint|mediumint|int|varchar|decimal)\b(?:\((\d+)(?:,(\d+))?\))?(\s+unsigned)?/mi',
                $sql,
                $columns,
                PREG_SET_ORDER,
            );
            foreach ($columns as $column) {
                $type = strtolower($column[2]);
                // The length of a text or the digits of a decimal, and its decimal places
                $size = (int) ($column[3] ?? 0);
                if ($type === 'varchar') {
                    $limit = $size;
                } elseif ($type === 'decimal') {
                    $scale = (int) ($column[4] ?? 0);
                    $max = 10.0 ** ($size - $scale) - 10.0 ** -$scale;
                    $limit = [-$max, $max];
                } else {
                    $half = 2.0 ** (self::INTEGER_BITS[$type] - 1);
                    $limit = isset($column[5]) ? [0.0, 2 * $half - 1] : [-$half, $half - 1];
                }
                $limits[(string) $table][$column[1]] = $limit;
            }
        }

        return new self($limits);
    }

    /** Why the game cannot be stored, or null. */
    public function problem(Game $game): ?string {
        try {
            $rows = [['games', GameRows::gameValues($game)]];
            $settings = GameRows::settingsTable($game->system);
            if ($settings !== null) {
                $rows[] = [$settings, GameRows::settingsValues($game->settings) ?? []];
            }
            foreach ($game->teams() as $team) {
                $rows[] = ['game_teams', GameRows::teamValues($team)];
            }
            $stats = GameRows::statsTable($game->system);
            foreach ($game->players() as $player) {
                $rows[] = ['game_players', GameRows::playerValues($player)];
                if ($stats !== null) {
                    $rows[] = [$stats, GameRows::statsValues($player->stats) ?? []];
                }
                foreach ($player->hitsOnPlayers() as $hit) {
                    $rows[] = ['game_hits', ['count' => $hit->count]];
                }
            }
        } catch (JsonException $e) {
            return 'its meta data cannot be written as JSON: ' . $e->getMessage();
        }

        foreach ($rows as [$table, $row]) {
            foreach ($row as $column => $value) {
                $limit = $this->limits[$table][$column] ?? null;
                if ($limit === null || $value === null) {
                    continue;
                }
                if (is_int($limit)) {
                    if (is_string($value) && mb_strlen($value) > $limit) {
                        return $table . '.' . $column . ' is longer than ' . $limit . ' characters';
                    }
                } elseif ((is_int($value) || is_float($value)) && ($value < $limit[0] || $value > $limit[1])) {
                    return $table . '.' . $column . ' = ' . $value . ' does not fit the column';
                }
            }
        }

        return null;
    }
}
