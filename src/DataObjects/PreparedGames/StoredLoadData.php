<?php

declare(strict_types=1);

namespace App\DataObjects\PreparedGames;

/**
 * The load data of a prepared game as it is stored: the body its sender posted. Nothing read the fields below while
 * they were left out of the list, so they hold whatever the sender put there: they are read as far as they can be, and
 * one that cannot be is left out, as if it was never sent.
 */
final class StoredLoadData
{
    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    public static function readable(array $data): array {
        self::bool($data, 'hideResults');
        self::bool($data, 'hiddenTeams');
        self::table($data);
        if (isset($data['players']) && is_array($data['players'])) {
            foreach ($data['players'] as &$player) {
                if ( ! is_array($player)) {
                    continue;
                }
                self::bool($player, 'birthday');
                self::number($player, 'skill');
                self::number($player, 'rating');
                // Stars are whole.
                if (isset($player['skill'])) {
                    $player['skill'] = (int) round($player['skill']);
                }
            }
            unset($player);
        }
        return $data;
    }

    /** @param array<mixed> $data */
    private static function bool(array &$data, string $field): void {
        if ( ! isset($data[$field])) {
            return;
        }
        $value = filter_var($data[$field], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
        if ($value === null) {
            unset($data[$field]);
            return;
        }
        $data[$field] = $value;
    }

    /** @param array<mixed> $data */
    private static function number(array &$data, string $field): void {
        if ( ! isset($data[$field])) {
            return;
        }
        if ( ! is_numeric($data[$field])) {
            unset($data[$field]);
            return;
        }
        $data[$field] += 0;
    }

    /**
     * A table is `{id, name}`; its id alone is one too.
     *
     * @param array<mixed> $data
     */
    private static function table(array &$data): void {
        if ( ! isset($data['table'])) {
            return;
        }
        $table = is_array($data['table']) ? $data['table'] : ['id' => $data['table']];
        if ( ! is_numeric($table['id'] ?? null)) {
            unset($data['table']);
            return;
        }
        $data['table'] = [
            'id'   => (int) $table['id'],
            'name' => is_scalar($table['name'] ?? null) ? (string) $table['name'] : '',
        ];
    }
}
