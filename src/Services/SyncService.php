<?php

declare(strict_types=1);

/**
 * @author Tomáš Vojík <xvojik00@stud.fit.vutbr.cz>, <vojik@wboy.cz>
 */

namespace App\Services;

use App\Core\App;
use App\Core\Telemetry\Telemetry;
use App\GameModels\Factory\GameFactory;
use App\Services\LaserLiga\Outbox\LaserLigaOutbox;
use App\Services\LaserLiga\Outbox\OutboxDelivery;
use Dibi\Row;
use Throwable;

/**
 * Service class for synchronization functions with public API
 */
class SyncService
{
    /**
     * Synchronize not synchronized games to public
     *
     * @param  int  $limit  Maximum number of games to sync
     * @param  float|null  $timeout  Timeout for each request in seconds
     *
     * @return int
     * @throws Throwable
     */
    public static function syncGames(int $limit = 5, ?float $timeout = null): int {
        $logger = Telemetry::logger(LOG_DIR, 'sync');
        /** @var Row[] $gameRows */
        $gameRows = GameFactory::queryGames(true, fields: ['sync'])
            ->where('[sync] = 0')
            ->limit($limit)
            ->orderBy('start')
            ->desc()
            ->fetchAll(cache: false);

        $outbox = App::getServiceByType(LaserLigaOutbox::class);
        assert($outbox instanceof LaserLigaOutbox);
        if ($outbox->isEnabled()) {
            // Games saved unsent are queued already; this finds those saved while the outbox was off.
            foreach ($gameRows as $row) {
                $outbox->enqueueMissingGame($row->code);
            }
            $delivery = App::getServiceByType(OutboxDelivery::class);
            assert($delivery instanceof OutboxDelivery);
            return $delivery->deliver($limit);
        }

        if (empty($gameRows)) {
            $logger->info('No games to synchronize.');
            return 0;
        }

        $message = 'Starting sync for games: ' . implode(
            ', ',
            array_map(
                static function (object $row) {
                    return $row->id_game . ' - ' . $row->code;
                },
                $gameRows,
            ),
        );
        $logger->info($message);

        // Split games by their system
        $systems = [];
        foreach ($gameRows as $row) {
            if ( ! isset($systems[$row->system])) {
                $systems[$row->system] = [];
            }
            $game = GameFactory::getByCode($row->code);
            if (isset($game)) {
                $systems[$row->system][] = $game;
            }
        }

        $synced = 0;

        // Time it
        $start = microtime(true);
        $systemTimes = [];
        // Sync each system individually
        foreach ($systems as $system => $games) {
            $systemStart = microtime(true);
            $logger->info('Synchronizing "' . $system . '" system. (' . count($games) . ' games)');
            $systemTimes[$system] = 0.0;
            // Send request in batches of 2 games max
            //$batchNum = 1;
            foreach ($games as $key => $game) {
                if ( ! $game->sync()) {
                    $logger->warning('Failed to synchronize "' . $system . '" system (game ' . $key . ')');
                    continue;
                }
                $synced++;
            }
            $systemTimes[$system] += microtime(true) - $systemStart;
        }
        $message = 'Synchronization end. Times: ';
        foreach ($systemTimes as $system => $time) {
            $message .= $system . ': ' . $time . 's (avg: ' . ($time / count($systems[$system])) . 's), ';
        }
        $message .= 'total: ' . (microtime(true) - $start) . 's.';
        $logger->info($message);

        return $synced;
    }
}
