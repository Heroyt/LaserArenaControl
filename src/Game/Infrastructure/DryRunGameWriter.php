<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Lsr\Db\Connection;
use Lsr\LgDomain\Migration\AnomalyKind;
use Lsr\LgDomain\Migration\GameWriter;
use Lsr\LgDomain\Migration\LegacyAnomaly;
use Lsr\LgDomain\Migration\MappedGame;

/**
 * Writes nothing: reports the games the writer would leave out, because the tables cannot hold them or because another
 * stored game, or an earlier one of the run, has their code.
 */
final readonly class DryRunGameWriter implements GameWriter
{
    public function __construct(
        private Connection      $db,
        private UnstorableGames $unstorable,
        private DryRunCodes     $codes,
    ) {
    }

    /**
     * @param list<MappedGame> $games
     *
     * @return list<LegacyAnomaly>
     */
    public function write(array $games): array {
        $games = $this->unstorable->filter($games);
        if ($games === []) {
            return [];
        }
        $codes = array_map(static fn (MappedGame $mapped): string => $mapped->game->code, $games);
        $stored = [];
        foreach (QueryRows::fetch($this->db, 'SELECT [id], [code] FROM [games] WHERE [code] IN %in', $codes) as $row) {
            $stored[mb_strtolower($row->string('code'))] = $row->int('id');
        }

        $rejected = [];
        foreach ($games as $mapped) {
            $code = mb_strtolower($mapped->game->code);
            if (
                (isset($stored[$code]) && $stored[$code] !== $mapped->game->id)
                || ! $this->codes->claim($code, $mapped->game->system->value . ':' . $mapped->legacyId)
            ) {
                $rejected[] = new LegacyAnomaly(
                    $mapped->game->system,
                    $mapped->legacyId,
                    AnomalyKind::DuplicateCode,
                    'the code ' . $mapped->game->code . ' belongs to another game',
                );
            }
        }

        return $rejected;
    }
}
