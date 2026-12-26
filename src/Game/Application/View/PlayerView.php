<?php

declare(strict_types=1);

namespace App\Game\Application\View;

use App\GameModels\Game\PlayerTrophy;
use Lsr\Lg\Results\LaserMaxx\Evo5\BonusCounts;
use Lsr\LgDomain\Game\Player;
use Lsr\LgDomain\Game\Stats\Evo5PlayerStats;
use Lsr\LgDomain\Game\Stats\LaserMaxxPlayerStats;
use Lsr\LgDomain\Trophy\Trophy;
use Lsr\LgDomain\Trophy\TrophyCalculator;

/**
 * A player of a {@see GameView}, with the member names of the legacy player models.
 */
final class PlayerView
{
    public int $id {
        get => $this->domain->id ?? 0;
    }
    public string $name {
        get => $this->domain->name;
    }
    public int $vest {
        get => $this->domain->vest;
    }
    public int $score {
        get => $this->domain->score;
    }
    public int $skill {
        get => $this->domain->skill;
    }
    public int $shots {
        get => $this->domain->shots;
    }
    public int $accuracy {
        get => $this->domain->accuracy;
    }
    public int $hits {
        get => $this->domain->hits;
    }
    public int $deaths {
        get => $this->domain->deaths;
    }
    public int $miss {
        get => $this->domain->miss();
    }
    public int $position {
        get => $this->domain->position;
    }
    public int $hitsOther {
        get => $this->domain->hitsOther;
    }
    public int $hitsOwn {
        get => $this->domain->hitsOwn;
    }
    public int $deathsOther {
        get => $this->domain->deathsOther;
    }
    public int $deathsOwn {
        get => $this->domain->deathsOwn;
    }
    public ?int $tournamentPlayerId {
        get => $this->domain->tournamentPlayerId;
    }
    public int $shotPoints {
        get => $this->laserMaxx()->shotPoints ?? 0;
    }
    public int $scoreBonus {
        get => $this->laserMaxx()->scoreBonus ?? 0;
    }
    public int $scorePowers {
        get => $this->laserMaxx()->scorePowers ?? 0;
    }
    public int $scoreMines {
        get => $this->laserMaxx()->scoreMines ?? 0;
    }
    public int $scoreAccuracy {
        get => $this->laserMaxx()->scoreAccuracy ?? 0;
    }
    public int $ammoRest {
        get => $this->laserMaxx()->ammoRest ?? 0;
    }
    public int $minesHits {
        get => $this->laserMaxx()->minesHits ?? 0;
    }
    /** EVO-5 counts the bonuses by kind; null for other systems, as their legacy models have no such property */
    public ?BonusCounts $bonus {
        get {
            $stats = $this->domain->stats;
            return $stats instanceof Evo5PlayerStats
                ? new BonusCounts($stats->bonus->agent, $stats->bonus->invisibility, $stats->bonus->machineGun, $stats->bonus->shield)
                : null;
        }
    }
    /** The team's colour; without a team 2 in a solo game and 0 otherwise */
    public int $color {
        get => $this->team->color ?? ($this->game->mode?->isSolo() ? 2 : 0);
    }
    public ?PlayerView $favouriteTarget {
        get => $this->view($this->domain->favouriteTarget());
    }
    public ?PlayerView $favouriteTargetOf {
        get => $this->view($this->domain->favouriteTargetOf());
    }

    public function __construct(
        public readonly Player    $domain,
        public readonly GameView  $game,
        public readonly ?TeamView $team,
    ) {
    }

    public function getHitsPlayer(PlayerView $player): int {
        return $this->domain->hitsOnPlayer($player->domain);
    }

    public function getRemainingLives(): int {
        return $this->domain->remainingLives();
    }

    public function getMines(): int {
        return $this->laserMaxx()?->bonusCount() ?? 0;
    }

    public function getBonusCount(): int {
        return $this->getMines();
    }

    /**
     * The trophy the player is shown with, as the legacy model picks it.
     *
     * @return array{name:string,description:string,icon:string}
     */
    public function getBestAt(): array {
        $calculator = new TrophyCalculator();
        $groups = [Trophy::special(), Trophy::rare(), Trophy::classic($this->game->system), Trophy::other()];
        foreach ($groups as $trophies) {
            foreach ($trophies as $trophy) {
                // Whether these two count team mates follows the mode, as on the legacy model, not the game's type,
                // which the library's calculator takes
                $obtained = match ($trophy) {
                    Trophy::TeamHalf => $this->isTeamHalf(),
                    Trophy::Fair     => $this->isFair(),
                    default          => $calculator->check($this->domain, $trophy),
                };
                if ($obtained) {
                    return PlayerTrophy::getFields()[$trophy->value];
                }
            }
        }
        return PlayerTrophy::getFields()[Trophy::Average->value];
    }

    /** About half of the score of a team of more than one player */
    private function isTeamHalf(): bool {
        return ! $this->game->mode?->isSolo()
            && $this->score > 0
            && $this->team !== null
            && $this->team->score !== 0
            && $this->team->playerCount > 1
            && ($this->score / $this->team->score) > 0.45;
    }

    /** Hit every enemy about as many times: no count is 4 or more from the average */
    private function isFair(): bool {
        $solo = $this->game->mode?->isSolo() ?? false;
        $hits = [];
        foreach ($this->domain->hitsOnPlayers() as $hit) {
            if ($solo || $this->game->player($hit->target)->color !== $this->color) {
                $hits[] = $hit->count;
            }
        }
        if ($hits === []) {
            return false;
        }
        $average = array_sum($hits) / count($hits);
        return max(array_map(static fn (int $count): float => abs($count - $average), $hits)) < 4;
    }

    private function laserMaxx(): ?LaserMaxxPlayerStats {
        return $this->domain->stats instanceof LaserMaxxPlayerStats ? $this->domain->stats : null;
    }

    private function view(?Player $player): ?PlayerView {
        return $player === null ? null : $this->game->player($player);
    }
}
