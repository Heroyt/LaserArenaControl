<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Dibi\Exception;
use InvalidArgumentException;
use JsonException;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Mode\GameMode;
use Lsr\LgDomain\Mode\ModeLookup;
use Lsr\LgDomain\Mode\Pod\PodLayout;
use Lsr\LgDomain\Mode\Pod\PodRole;
use Lsr\LgDomain\Mode\Pod\PodSlot;
use Lsr\LgDomain\Mode\SettingsSnapshot;
use Throwable;

/**
 * The mode catalogue cache of the arena (`mode_catalogue`, `arena_pods`) and the snapshots of its loads. The forks of an arena (`mode_forks`) are not applied: nothing defines yet
 * how they are stored.
 */
final readonly class DibiModeCatalogue implements ModeLookup
{
    public function __construct(private Connection $db, private DibiLoadSnapshots $loads) {
    }

    /**
     * @throws Exception
     * @throws JsonException
     */
    public function byCode(string $code, ?int $arenaId = null): ?GameMode {
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [definition] FROM [mode_catalogue] WHERE [code] = %s AND [active] = 1 AND %SQL ORDER BY [origin] LIMIT 1',
            $code,
            $this->visibleTo($arenaId),
        );

        return isset($rows[0]) ? self::mode($rows[0]->string('definition')) : null;
    }

    public function snapshotOfLoad(string $loadId): ?SettingsSnapshot {
        return $this->loads->find($loadId);
    }

    /**
     * @return list<GameMode>
     * @throws Exception
     * @throws JsonException
     */
    public function modes(?int $arenaId = null): array {
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [code], [definition] FROM [mode_catalogue] WHERE [active] = 1 AND %SQL ORDER BY [origin], [code]',
            $this->visibleTo($arenaId),
        );
        $modes = [];
        foreach ($rows as $row) {
            $modes[$row->string('code')] ??= self::mode($row->string('definition'));
        }

        return array_values($modes);
    }

    /**
     * Put a mode into the cache, replacing the one with its code and arena. As in the domain, a local mode never uses the
     * code of a central mode, whatever the arena and the case of the letters.
     *
     * @param bool $local A mode of the arena only; the schema refuses a rankable one
     *
     * @throws InvalidArgumentException The code belongs to a mode of the other origin; nothing is written
     * @throws Exception
     * @throws JsonException
     * @throws Throwable
     */
    public function save(GameMode $mode, bool $local = false, ?int $arenaId = null): void {
        $origin = $local ? 'local' : 'central';
        $values = [
            'arena_id'   => $arenaId,
            'origin'     => $origin,
            'code'       => $mode->code,
            'name'       => $mode->name,
            'game_type'  => $mode->type->value,
            'systems'    => $mode->systems === []
                ? null
                : implode(',', array_map(static fn (System $system): string => $system->value, $mode->systems)),
            'rankable'   => $mode->rankable,
            'public'     => $mode->public,
            'active'     => true,
            'definition' => json_encode($mode->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        $this->db->transaction(function () use ($values, $mode, $origin): bool {
            // The collation of the column compares the codes without case; the lock holds until the write
            $taken = $this->db->query(
                'SELECT [code] FROM [mode_catalogue] WHERE [code] = %s AND [origin] <> %s LIMIT 1 FOR UPDATE',
                $mode->code,
                $origin,
            )->fetchSingle();
            if ($taken !== null) {
                throw new InvalidArgumentException(
                    'The ' . $origin . ' mode ' . $mode->code . ' cannot be saved: a '
                    . ($origin === 'local' ? 'central' : 'local') . ' mode already has this code.',
                );
            }
            $this->db->query('INSERT INTO [mode_catalogue] %v ON DUPLICATE KEY UPDATE %a', $values, $values);

            return true;
        });
    }

    /**
     * The pods of the arena; a slot without a row has nothing installed.
     *
     * @throws Exception
     */
    public function layout(?int $arenaId = null): PodLayout {
        $slots = PodLayout::empty()->slots;
        foreach (QueryRows::fetch($this->db, 'SELECT * FROM [arena_pods] WHERE [arena_key] = %i', $arenaId ?? 0) as $row) {
            $index = $row->int('slot');
            $slots[$index] = new PodSlot(
                $index,
                $row->string('name'),
                $row->string('location'),
                $row->bool('installed'),
                PodRole::tryFrom($row->string('role')),
            );
        }

        return new PodLayout($slots);
    }

    /** For `%SQL`, which takes the text as it is: identifiers are quoted here, not by dibi. */
    private function visibleTo(?int $arenaId): string {
        return $arenaId === null
            ? '`arena_id` IS NULL'
            : "((`arena_id` IS NULL AND `origin` = 'central') OR `arena_id` = " . $arenaId . ')';
    }

    /**
     * @throws JsonException
     */
    private static function mode(string $definition): GameMode {
        /** @var array<array-key, mixed> $data */
        $data = json_decode($definition, true, 512, JSON_THROW_ON_ERROR);

        return GameMode::fromArray($data);
    }
}
