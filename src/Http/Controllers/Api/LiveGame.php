<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Agent\Live\LiveGameState;
use App\Agent\Live\LiveGameView;
use App\Agent\Live\LiveStateStore;
use App\Models\System;
use Lsr\Core\Controllers\ApiController;
use Lsr\Core\Requests\Request;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The live state of the running game of a system (LAC-90): what the agent's `liveEvent` messages say. Until Mercure
 * (LAC-23) pushes it, the gate and operator screens read it here.
 *
 * It is public, like the rest of what a gate screen shows (D-118: names, LaserLiga codes, ranking and game information
 * are public everywhere, and the internal identifiers it carries are not secret).
 */
class LiveGame extends ApiController
{
    public function __construct(private readonly LiveStateStore $store, private readonly ClockInterface $clock) {
    }

    /**
     * `GET /api/live/{id}`: the current game and the state of the feed. `?events=1` adds the kept events of the game
     * (without rankings), `after` is the last `seq` the caller has, `limit` at most 500. `view` is what the screens
     * draw (LAC-91): the game's phase, the remaining time and the freshness of the feed worked out at the time of the
     * request, and the ranking reduced to who stands where.
     */
    public function show(Request $request, System $system): ResponseInterface {
        $systemId = (int) $system->id;
        $state = $this->store->system($systemId);
        $game = $state?->currentGameSeq === null ? null : $this->store->game($systemId, $state->run, $state->currentGameSeq);

        $body = [
            'system'     => ['id' => $systemId, 'name' => $system->name],
            'run'        => $state?->run,
            'lastSeq'    => $state?->lastSeq,
            'lostEvents' => $state?->lostEvents,
            'dropped'    => $state?->dropped,
            'merged'     => $state?->merged,
            'peers'      => $state->peers ?? [],
            'updatedAt'  => $state?->updatedAt,
            'game'       => $game?->toArray(),
            'view'       => $game instanceof LiveGameState
                ? LiveGameView::fromState($game, $system->type->value, $this->clock->now())->toArray()
                : null,
        ];
        if ($state !== null && $game instanceof LiveGameState && $request->getGet('events') !== null) {
            $after = max(0, (int) $request->getGet('after', 0));
            $limit = min(500, max(1, (int) $request->getGet('limit', 500)));
            $body['events'] = array_map(
                static fn ($event): array => $event->toArray(),
                $this->store->events($systemId, $state->run, $game->gameSeq, $after, $limit),
            );
        }

        return $this->respond($body);
    }
}
