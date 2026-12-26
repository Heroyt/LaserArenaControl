<?php

declare(strict_types=1);

namespace App\Services\LaserLiga;

use App\Competition\Models\Tournament;
use App\Competition\Services\TournamentProvider;
use App\Game\Application\LegacyFormat\LegacyGameData;
use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameReader;
use App\Game\Application\Query\StoredGame;
use App\Game\Infrastructure\DibiLigaState;
use App\GameModels\Game\Lasermaxx\Game as LegacyGame;
use App\Services\FeatureConfig;
use App\Services\LaserLiga\Outbox\LaserLigaOutbox;
use GuzzleHttp\Exception\GuzzleException;
use JsonException;
use Lsr\Db\Connection;
use Lsr\LgDomain\Game\Game;
use Lsr\ObjectValidation\Exceptions\ValidationException;
use Psr\Clock\ClockInterface;

/**
 * Sends games of the unified tables to LaserLiga, in the format of its v1 API: {@see LigaApi::syncGames()} for the
 * legacy models.
 */
final readonly class StoredGameSender
{
    public function __construct(
        private GameReader         $reader,
        private LegacyGameData     $data,
        private LigaApi            $api,
        private PlayerProvider     $players,
        private DibiLigaState      $state,
        private TournamentProvider $tournaments,
        private LaserLigaOutbox    $outbox,
        private FeatureConfig      $features,
        private Connection         $db,
        private ClockInterface     $clock,
    ) {
    }

    /**
     * Send the stored games and mark those LaserLiga accepted. Codes without a game are ignored.
     *
     * @param list<string> $codes
     *
     * @return bool Whether every game is marked: false also for one that is not finished, which is not sent, and for one
     *              imported again while it was on its way, which stays to be sent
     */
    public function send(array $codes, ?float $timeout = null): bool {
        return $codes === [] || $this->sendAndMark($this->reader->find(new GameFilter(codes: $codes)), $timeout);
    }

    /**
     * Send the games right after their import, as the legacy import sent them, and mark them.
     * {@see LegacyGameData::ofImported()}
     *
     * @param list<LegacyGame<*, *>> $parsed The games as the parser read them, stored already
     */
    public function sendImported(array $parsed): bool {
        $byCode = [];
        foreach ($parsed as $game) {
            $byCode[$game->code] = $game;
        }

        return $byCode === []
            || $this->sendAndMark($this->reader->find(new GameFilter(codes: array_keys($byCode))), null, $byCode);
    }

    /**
     * Send the finished games, one request per system, without marking them as sent: the outbox marks them together with
     * its row. A player who registered the game on LaserLiga gets the account first.
     *
     * @param list<StoredGame> $games
     * @param array<string,LegacyGame<*, *>> $parsed The games as the parser read them, by code, for the send right after
     *                                               their import
     *
     * @return list<Game> Those LaserLiga accepted
     */
    public function deliver(array $games, ?float $timeout = null, array $parsed = []): array {
        $bySystem = [];
        foreach ($games as $stored) {
            if ($stored->game->isFinished($this->clock->now())) {
                $bySystem[$stored->game->system->value][] = $stored;
            }
        }

        $accepted = [];
        foreach ($bySystem as $system => $list) {
            $assigned = [];
            foreach ($list as $stored) {
                $assigned[(int) $stored->game->id] = $this->assignAccounts($stored, linked: $parsed === []);
            }
            $data = $parsed === [] ? $this->data->ofAll($list, $assigned) : $this->data->ofImported($list, $parsed);
            if ( ! $this->api->postGames($system, $data, $timeout)) {
                continue;
            }
            array_push($accepted, ...array_map(static fn (StoredGame $stored): Game => $stored->game, $list));
            $this->sendTournaments($data);
        }

        return $accepted;
    }

    /**
     * Send a game again after it changed: it counts as not sent until LaserLiga accepted it. With the outbox on, it is
     * only queued.
     *
     * @return bool False when there is no such game, or it was to be sent now and was not
     */
    public function resend(string $code): bool {
        $stored = $this->reader->byCode($code);
        if ($stored === null) {
            return false;
        }
        $this->db->transaction(function () use ($stored): bool {
            $this->state->markSynced([$stored->game], null);
            if ($this->outbox->isEnabled()) {
                $this->outbox->enqueueGame($stored->game->code);
            }

            return true;
        });

        return $this->outbox->isEnabled()
            || ($this->features->isFeatureEnabled('liga') && $this->send([$code]));
    }

    /**
     * @param list<StoredGame> $games
     * @param array<string,LegacyGame<*, *>> $parsed
     */
    private function sendAndMark(array $games, ?float $timeout, array $parsed = []): bool {
        $marked = $this->state->markSynced($this->deliver($games, $timeout, $parsed), $this->clock->now());

        return count($marked) === count($games);
    }

    /**
     * Give the players of the game the accounts LaserLiga holds for them by vest, unless they have one.
     *
     * @param bool $linked Whether the players of one name in a team are one entry: an account then belongs to every
     *                     vest of the entry, and only its first vest finds it
     *
     * @return list<int> The vests of the player entries that got one now
     */
    private function assignAccounts(StoredGame $stored, bool $linked): array {
        $assigned = [];
        try {
            $users = $this->api->getGameUsers($stored->game->code);
            if ($users === []) {
                return [];
            }
            $entries = $linked ? $this->data->entries($stored) : null;
            foreach ($users as $vest => $userData) {
                $vests = $entries === null ? [(int) $vest] : $entries[(int) $vest] ?? null;
                if ($vests === null) {
                    continue;
                }
                $first = $stored->game->player($vests[0]);
                if ($first === null || $first->userId !== null) {
                    continue;
                }
                $user = $this->players->getPlayerObjectFromData($userData);
                if ( ! isset($user->id)) {
                    $user->save();
                }
                foreach ($vests as $member) {
                    $player = $stored->game->player($member);
                    if ($player !== null && $player->id !== null && $user->id !== null) {
                        $player->userId = $user->id;
                        $this->state->setAccount($stored->game, $player->id, $user->id);
                    }
                }
                $assigned[] = $vests[0];
            }
        } catch (GuzzleException | ValidationException) {
        }

        return $assigned;
    }

    /**
     * A tournament whose match was sent goes too, so that LaserLiga has its standings.
     *
     * @param list<array<string,mixed>> $games
     */
    private function sendTournaments(array $games): void {
        $ids = [];
        foreach ($games as $game) {
            if (is_int($game['tournament'])) {
                $ids[$game['tournament']] = true;
            }
        }
        foreach (array_keys($ids) as $id) {
            try {
                $this->tournaments->syncGames(Tournament::get($id));
            } catch (JsonException | ValidationException $e) {
                bdump($e);
            }
        }
    }
}
