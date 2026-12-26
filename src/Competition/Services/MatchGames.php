<?php

declare(strict_types=1);

namespace App\Competition\Services;

use App\Competition\Models\Game as TournamentGame;
use App\Competition\Models\Tournament;
use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameIndex;
use App\Game\Application\Query\GameRow;
use App\Game\Application\Query\GameSort;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Application\View\GameView;
use App\Game\Application\View\GameViews;
use App\GameModels\Game\Game;
use WeakMap;

/**
 * The games the matches of a tournament were played as. A match holds the code of its game, which is read from the
 * legacy game tables or from the unified ones.
 */
final class MatchGames
{
    /**
     * Whether the game of a code is stored, by the tournament of the match. Kept as long as the tournament model, which
     * a worker forgets with each request.
     *
     * @var WeakMap<Tournament,array<string,bool>>
     */
    private WeakMap $stored;

    public function __construct(
        private readonly UnifiedGamesSwitch $unified,
        private readonly GameIndex          $index,
        private readonly GameViews          $views,
    ) {
        $this->stored = new WeakMap();
    }

    /**
     * Whether the match has a game. Asking about every match of a tournament costs one query with the unified tables.
     */
    public function isPlayed(TournamentGame $match): bool {
        if ( ! $this->unified->enabled) {
            return $match->game !== null;
        }
        $code = $match->code;
        if ($code === null) {
            return false;
        }

        $tournament = $match->tournament;
        $stored = $this->stored[$tournament] ?? null;
        if ($stored === null) {
            $stored = [];
            foreach ($this->index->rows(new GameFilter(tournamentId: $tournament->id)) as $row) {
                $stored[$row->code] = true;
            }
            // Read just now: a code that is not among them is of a game that is gone
            $stored[$code] ??= false;
        }
        // Asked about for the first time since: a match paired after the games were read
        $stored[$code] ??= $this->index->count(new GameFilter(codes: [$code])) > 0;
        $this->stored[$tournament] = $stored;

        return $stored[$code];
    }

    /**
     * The whole game of the match, to show its result.
     *
     * @return Game<*, *>|GameView|null
     */
    public function of(TournamentGame $match): Game|GameView|null {
        if ( ! $this->unified->enabled) {
            return $match->game;
        }
        return $match->code === null ? null : $this->views->byCode($match->code);
    }

    /**
     * From the unified tables, what {@see TournamentProvider::getUnpairedResultGames()} takes from the legacy ones: of
     * the latest finished games of the tournament's first day, those no match of any tournament points to.
     *
     * @param int<1,max> $limit
     *
     * @return list<GameView> The latest ended first
     */
    public function unpaired(Tournament $tournament, int $limit = 30): array {
        $latest = array_map(
            static fn (GameRow $row): string => $row->code,
            $this->index->rows(
                new GameFilter(from: $tournament->start, to: $tournament->start, finished: true),
                GameSort::End,
                limit: $limit * 3,
            ),
        );

        return $latest === []
            ? []
            : $this->views->find(new GameFilter(codes: $latest, inTournament: false), GameSort::End, limit: $limit);
    }
}
