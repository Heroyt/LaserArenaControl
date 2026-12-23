<?php

declare(strict_types=1);

namespace App\Arena\Tables\Services;

use App\Arena\Tables\Models\Table;
use App\Core\Extensions\GameDataExtensionInterface;
use App\GameModels\Game\Game;
use App\GameModels\Game\Player;
use App\GameModels\Game\Team;
use Dibi\Row;
use Lsr\Logging\Exceptions\DirectoryCreationException;
use Lsr\ObjectValidation\Exceptions\ValidationException;
use Lsr\Orm\Exceptions\ModelNotFoundException;

class GameDataExtension implements GameDataExtensionInterface
{
    public function __construct(
        private readonly TableGameLinks $links,
    ) {
    }

    public function init(Game|Team|Player $game): void {
    }

    public function parseRow(Row $row, Game|Team|Player $game): void {
        $table = null;
        if (isset($row->id_table)) {
            try {
                $table = Table::get((int)$row->id_table);
            } catch (ModelNotFoundException | ValidationException | DirectoryCreationException) {
            }
        }
        $game->table = $table;
    }

    /**
     * @inheritDoc
     */
    public function addQueryData(array &$data, Game|Team|Player $game): void {
        $data['id_table'] = $game->table?->id;
    }

    public function addJsonData(array &$data, Game|Team|Player $game): void {
        if (isset($game->table)) {
            $data['table'] = $game->table;
        }
    }

    public function save(Game|Team|Player $game): bool {
        // Beside `id_table` in the game's row, which this is saved with in one transaction.
        if ($game instanceof Game && ! empty($game->code)) {
            $this->links->link($game->code, $game->table?->id);
        }
        return true;
    }
}
