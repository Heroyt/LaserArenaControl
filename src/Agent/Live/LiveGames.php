<?php

declare(strict_types=1);

namespace App\Agent\Live;

use Psr\Clock\ClockInterface;

/**
 * Finds the live game a screen should show. It holds no state of its own (the state is in the {@see LiveStateStore}),
 * so it is safe in a long-running worker.
 */
readonly class LiveGames
{
    public function __construct(
        private LiveStateStore       $store,
        private LiveSystemDirectory  $systems,
        private ClockInterface       $clock,
    ) {
    }

    /**
     * The current live game of one system, whatever its phase.
     */
    public function forSystem(int $systemId, string $systemType): ?LiveGameView {
        $system = $this->store->system($systemId);
        if ($system === null || $system->currentGameSeq === null) {
            return null;
        }
        $game = $this->store->game($systemId, $system->run, $system->currentGameSeq);
        return $game === null ? null : LiveGameView::fromState($game, $systemType, $this->clock->now());
    }

    /**
     * The game to show for gate screens of the given system types: of the systems with a game worth showing, the one
     * that was heard from last.
     *
     * @param list<string> $types
     */
    public function current(array $types): ?LiveGameView {
        $best = null;
        foreach ($this->systems->ofTypes($types) as $systemId => $type) {
            $view = $this->forSystem($systemId, $type);
            if ($view === null || ! $view->isShown()) {
                continue;
            }
            if ($best === null || strcmp((string) $view->updatedAt, (string) $best->updatedAt) > 0) {
                $best = $view;
            }
        }
        return $best;
    }
}
