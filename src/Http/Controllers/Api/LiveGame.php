<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveGames;
use App\Agent\Live\LiveGameState;
use App\Agent\Live\LiveHiddenEnd;
use App\Agent\Live\LiveStateStore;
use App\Models\System;
use Lsr\Core\Controllers\ApiController;
use Lsr\Core\Requests\Request;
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
    public function __construct(private readonly LiveStateStore $store, private readonly LiveGames $games) {
    }

    /**
     * `GET /api/live/{id}`: the current game and the state of the feed. `?events=1` adds the kept events of the game
     * (without rankings), `after` is the last `seq` the caller has, `limit` at most 500. `view` is what the screens
     * draw (LAC-91): the game's phase, the remaining time and the freshness of the feed worked out at the time of the
     * request, and the players with their hits, deaths and, when the game's rules are known, approximate scores. In the
     * hidden end of a game ({@see LiveHiddenEnd}) `view` holds the clock and, with `frozen` true, the players, teams
     * and counts of the last moment before it, with the events up to then; without such a picture only the team names.
     * `game` is null and nothing tells of a later event, unless the staff panel asks with `?full=1`.
     */
    public function show(Request $request, System $system): ResponseInterface {
        $systemId = (int) $system->id;
        $state = $this->store->system($systemId);
        $game = $state?->currentGameSeq === null ? null : $this->store->game($systemId, $state->run, $state->currentGameSeq);

        // The staff panel of the control page asks for everything; the screens and the public get the hidden end.
        $view = $game instanceof LiveGameState
            ? $this->games->view($game, $system->type->value, $request->getGet('full') === '1')
            : null;
        $hidden = $view !== null && $view->hidden;

        $body = [
            'system'     => ['id' => $systemId, 'name' => $system->name],
            'run'        => $state?->run,
            // The counters of the feed grow with every event: in the hidden end they would tell what goes on.
            'lastSeq'    => $hidden ? $view->cutSeq : $state?->lastSeq,
            'lostEvents' => $hidden ? null : $state?->lostEvents,
            'dropped'    => $hidden ? null : $state?->dropped,
            'merged'     => $hidden ? null : $state?->merged,
            'peers'      => $state->peers ?? [],
            'updatedAt'  => $hidden ? $view->cutAt : $state?->updatedAt,
            'game'       => $hidden ? null : $game?->toArray(),
            'view'       => $view?->toArray(),
        ];
        // Never an event later than what the view shows, also one stored since the state was read.
        $upTo = $hidden ? $view->cutSeq : ($game instanceof LiveGameState ? $game->lastSeq : null);
        if ($upTo !== null && $state !== null && $game instanceof LiveGameState && $request->getGet('events') !== null) {
            $after = max(0, (int) $request->getGet('after', 0));
            $limit = min(500, max(1, (int) $request->getGet('limit', 500)));
            $body['events'] = array_values(array_map(
                static fn (LiveEvent $event): array => $event->toArray(),
                array_filter(
                    $this->store->events($systemId, $state->run, $game->gameSeq, $after, $limit),
                    static fn (LiveEvent $event): bool => $event->seq <= $upTo,
                ),
            ));
        }

        return $this->respond($body);
    }
}
