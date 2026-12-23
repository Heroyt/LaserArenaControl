<?php

declare(strict_types=1);

namespace App\Game\Application;

use App\GameModels\Game\Game as AppGame;
use App\GameModels\Game\Lasermaxx\Game as LaserMaxxGame;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs the domain import beside the legacy one, after a game was saved, and logs where the two disagree. It writes
 * nothing and never fails an import. Off unless `LAC_DOMAIN_IMPORT_SHADOW` is set.
 */
class DomainImportShadow
{
    public function __construct(
        private readonly DomainImport    $import,
        private readonly LoggerInterface $logger,
        private readonly bool            $enabled = false,
    ) {
    }

    /**
     * @param AppGame<*, *> $saved The parsed game, as the legacy import saved it
     */
    public function run(AppGame $saved): void {
        if ( ! $this->enabled || ! $saved instanceof LaserMaxxGame) {
            return;
        }
        try {
            $game = $this->import->build($saved);
            $differences = [];
            foreach ($saved->players->getAll() as $player) {
                $skill = $game->player((int) $player->vest)?->skill;
                if ($skill !== $player->skill) {
                    $differences[(int) $player->vest] = ['legacy' => $player->skill, 'domain' => $skill];
                }
            }
            $this->logger->info(
                'Domain import shadow',
                ['code' => $game->code, 'players' => $game->playerCount(), 'skillDifferences' => $differences],
            );
        } catch (Throwable $e) {
            $this->logger->warning('Domain import shadow failed.', ['file' => $saved->resultsFile, 'exception' => $e]);
        }
    }
}
