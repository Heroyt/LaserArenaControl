<?php

declare(strict_types=1);

namespace App\Game\Application\View;

use Lsr\LgDomain\Game\Team;

/**
 * A team of a {@see GameView}, with the member names of the legacy team models.
 */
final class TeamView
{
    public int $id {
        get => $this->domain->id ?? 0;
    }
    public string $name {
        get => $this->domain->name;
    }
    public int $score {
        get => $this->domain->score;
    }
    public ?int $bonus {
        get => $this->domain->bonus;
    }
    public int $position {
        get => $this->domain->position;
    }
    public ?int $tournamentTeamId {
        get => $this->domain->tournamentTeamId;
    }
    public int $playerCount {
        get => $this->domain->playerCount();
    }
    /** @var ViewList<PlayerView> */
    public ViewList $players {
        get => $this->players ??= new ViewList($this->members);
    }
    /** @var ViewList<PlayerView> By score, the best first */
    public ViewList $playersSorted {
        get {
            if ( ! isset($this->playersSorted)) {
                $players = $this->members;
                usort($players, static fn (PlayerView $a, PlayerView $b): int => $b->score <=> $a->score);
                $this->playersSorted = new ViewList($players);
            }
            return $this->playersSorted;
        }
    }

    /** @var list<PlayerView> */
    private array $members = [];

    /** @param int $color The stored one, or the one the migration took from a second team of the same colour */
    public function __construct(
        public readonly Team     $domain,
        public readonly GameView $game,
        public readonly int      $color,
    ) {
    }

    /** @internal Called by {@see GameView} while it is built */
    public function addPlayer(PlayerView $player): void {
        $this->members[] = $player;
    }

    public function getScore(): int {
        return $this->domain->totalScore();
    }

    public function getTeamColor(): int {
        return $this->color;
    }

    public function getTeamBgClass(bool $includeSystem = false): string {
        return 'team-' . ($includeSystem ? $this->game::SYSTEM . '-' : '') . $this->color;
    }

    public function getDeaths(): int {
        return $this->domain->deaths();
    }

    public function getShots(): int {
        return $this->domain->shots();
    }

    public function getHits(): int {
        return $this->domain->hits();
    }

    public function getAccuracy(): float {
        return $this->domain->accuracy();
    }

    public function getHitsTeam(TeamView $team): int {
        // From the views' hits: linking players changes the counts of the legacy models, which their teams add up
        $sum = 0;
        foreach ($this->members as $player) {
            foreach ($player->getHitsPlayers() as $hit) {
                if ($hit->playerTarget->team?->color === $team->color) {
                    $sum += $hit->count;
                }
            }
        }
        return $sum;
    }
}
