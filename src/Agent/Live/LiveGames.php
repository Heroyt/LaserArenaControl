<?php

declare(strict_types=1);

namespace App\Agent\Live;

use App\Agent\AgentStatusReader;
use Lsr\Core\Config;
use Lsr\Core\Constants;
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
        private ?AgentStatusReader   $agents = null,
        private ?LiveHiddenEnd       $hiddenEnd = null,
        private ?Config              $config = null,
        private ?LiveModeNames       $modeNames = null,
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
        return $game === null ? null : $this->view($game, $systemType);
    }

    /**
     * A stored game as the screens show it at this moment.
     *
     * @param bool $full The staff's view: also the hidden end of the game
     */
    public function view(LiveGameState $game, string $systemType, bool $full = false): LiveGameView {
        $view = LiveGameView::fromState(
            $game,
            $systemType,
            $this->clock->now(),
            // The last heartbeat, not the last request: a long poll of a dead agent is answered, and counted, much later.
            $this->agents?->forSystem($game->systemId)->connection?->stateAt,
            // As long as the results would be shown.
            (int) ($this->config?->getConfig('ENV')['GAME_RESULTS_TIME'] ?? Constants::GAME_RESULTS_TIME),
            $this->modeNames,
            $this->powerSeconds(),
        );
        if ($full || ! LiveGameView::isSecret($view->remainingSeconds, $this->hiddenEnd?->minutes() ?? 0)) {
            return $view;
        }
        // Without an event in the hidden end the stored state is still the one from before it.
        $before = match ($game->frozen) {
            null    => $game,
            []      => null,
            default => LiveGameState::fromArray($game->frozen),
        };
        // The picture stands as it was at its last event: nothing of it may change under the blur.
        $now = $this->clock->now();
        // The console's times are read in LAC's zone, the update time is in UTC.
        $taken = LiveGameView::parse($before?->updatedAt, $now->getTimezone())?->setTimezone($now->getTimezone()) ?? $now;
        return $before === null
            ? $view->secret()
            : $view->frozen(
                LiveGameView::fromState($before, $systemType, $taken, modeNames: $this->modeNames, powerSeconds: $this->powerSeconds()),
                $before->lastSeq,
            );
    }

    /**
     * The times of the timed powers: `LIVE_SPY_SECONDS`, `LIVE_STEALTH_SECONDS`, `LIVE_BLAST_SECONDS` when the
     * installation sets them (they follow the pods' settings on the console).
     *
     * @return array<string, int>
     */
    private function powerSeconds(): array {
        $env = $this->config?->getConfig('ENV') ?? [];
        $seconds = [];
        foreach (LiveGameView::POWER_SECONDS as $power => $default) {
            $seconds[$power] = (int) ($env['LIVE_' . strtoupper($power) . '_SECONDS'] ?? $default);
        }
        return $seconds;
    }

    /**
     * How many systems there are of the given types.
     *
     * @param list<string> $types
     */
    public function systemCount(array $types): int {
        return count($this->systems->ofTypes($types));
    }

    /**
     * The game to show for gate screens of the given system types: of the systems with a game worth showing, one being
     * played and heard from, else one waiting for its results, else the one that was heard from last.
     *
     * @param list<string> $types
     */
    public function current(array $types): ?LiveGameView {
        $best = null;
        $bestKey = [];
        foreach ($this->systems->ofTypes($types) as $systemId => $type) {
            $view = $this->forSystem($systemId, $type);
            if ($view === null || ! $view->isShown()) {
                continue;
            }
            // A game whose agent went silent in the middle of it is shown only when there is nothing better.
            $key = [$view->phase === 'playing' && ! $view->interrupted, $view->awaitingResults, (string) $view->updatedAt];
            if ($best === null || $key > $bestKey) {
                $best = $view;
                $bestKey = $key;
            }
        }
        return $best;
    }
}
