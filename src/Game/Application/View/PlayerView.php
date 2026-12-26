<?php

declare(strict_types=1);

namespace App\Game\Application\View;

use App\GameModels\Game\PlayerTrophy;
use App\Models\Auth\Player as User;
use Lsr\Lg\Results\LaserMaxx\Evo5\BonusCounts;
use Lsr\LgDomain\Game\Player;
use Lsr\LgDomain\Game\Stats\Evo5PlayerStats;
use Lsr\LgDomain\Game\Stats\LaserMaxxPlayerStats;
use Lsr\LgDomain\Trophy\Trophy;
use Lsr\Orm\Exceptions\ModelNotFoundException;

/**
 * A player of a {@see GameView}, with the member names of the legacy player models. Several stored players who are one
 * person are a {@see LinkedPlayerView}.
 */
class PlayerView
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
    /** The linked LaserLiga player */
    public ?User $user {
        get {
            try {
                return $this->domain->userId === null ? null : User::get($this->domain->userId);
            } catch (ModelNotFoundException) {
                return null;
            }
        }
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
        get => $this->shots - $this->hits;
    }
    /** The place by score; {@see GameView} numbers them again when it links players, as the legacy model does */
    public int $position {
        get => $this->linkedPosition ?? $this->domain->position;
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
    /** The player this one hit the most (the first of equal ones) */
    public ?PlayerView $favouriteTarget {
        get {
            $favourite = null;
            $max = 0;
            foreach ($this->getHitsPlayers() as $hit) {
                if ($hit->count > $max) {
                    $max = $hit->count;
                    $favourite = $hit->playerTarget;
                }
            }
            return $favourite;
        }
    }
    /** The player who hit this one the most (the first of equal ones) */
    public ?PlayerView $favouriteTargetOf {
        get {
            $favourite = null;
            $max = 0;
            foreach ($this->game->players as $player) {
                if ($player->id !== $this->id && $player->getHitsPlayer($this) > $max) {
                    $max = $player->getHitsPlayer($this);
                    $favourite = $player;
                }
            }
            return $favourite;
        }
    }

    private ?int $linkedPosition = null;

    /** @var array<int,HitView>|null By the vest of the target */
    private ?array $hitViews = null;

    public function __construct(
        public readonly Player    $domain,
        public readonly GameView  $game,
        public readonly ?TeamView $team,
    ) {
    }

    /** @internal Called by {@see GameView} when it links players */
    public function setPosition(int $position): void {
        $this->linkedPosition = $position;
    }

    /** @return array<int,HitView> By the vest of the target */
    public function getHitsPlayers(): array {
        return $this->hitViews ??= $this->loadHits();
    }

    public function getHitsPlayer(PlayerView $player): int {
        return $this->getHitsPlayers()[$player->vest]->count ?? 0;
    }

    public function getRemainingLives(): int {
        return $this->game->lives - $this->deaths - $this->minesHits;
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
        $groups = [Trophy::special(), Trophy::rare(), Trophy::classic($this->game->system), Trophy::other()];
        foreach ($groups as $trophies) {
            foreach ($trophies as $trophy) {
                if ($this->hasTrophy($trophy)) {
                    return PlayerTrophy::getFields()[$trophy->value];
                }
            }
        }
        return PlayerTrophy::getFields()[Trophy::Average->value];
    }

    /**
     * Every trophy the player obtained.
     *
     * @return array<string,array{name:string,description:string,icon:string}> By its name
     */
    public function getAllBestAt(): array {
        return array_filter(
            PlayerTrophy::getFields(),
            fn (string $name): bool => ($trophy = Trophy::tryFrom($name)) !== null
                && $trophy !== Trophy::Average
                && $this->hasTrophy($trophy),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * The rules of the legacy `PlayerTrophy`: over the players of the view (the linked ones are one), and with the mode
     * deciding about team mates. The library's `TrophyCalculator` knows neither.
     */
    public function hasTrophy(Trophy $trophy): bool {
        if (in_array($trophy, Trophy::classic($this->game->system), true)) {
            return $this->game->getBestPlayer($trophy->value)?->id === $this->id;
        }
        return match ($trophy) {
            Trophy::HundredPercent    => $this->accuracy >= 95,
            Trophy::ZeroDeaths        => $this->deaths < 10,
            Trophy::Devil             => $this->score === 666 || $this->score === 6666 || $this->shots === 666,
            Trophy::NotFound          => $this->score === 404 || $this->score === 4040 || $this->score === 40400,
            Trophy::NotFoundShots     => $this->shots === 404,
            Trophy::TeamHalf          => $this->isTeamHalf(),
            Trophy::KdOne             => $this->deaths !== 0 && abs(($this->hits / $this->deaths) - 1) < 0.1,
            Trophy::KdTwo             => $this->deaths !== 0 && ($this->hits / $this->deaths) > 1.9,
            Trophy::KdHalf            => $this->deaths !== 0 && ($this->hits / $this->deaths) <= 0.65,
            Trophy::FiftyPercent      => $this->accuracy >= 50,
            Trophy::Zero              => $this->score === 0,
            Trophy::FivePercent       => $this->accuracy < 6,
            Trophy::FavouriteTarget   => $this->favouriteTarget !== null && $this->hits !== 0
                && $this->getHitsPlayer($this->favouriteTarget) / $this->hits > 0.45,
            Trophy::FavouriteTargetOf => $this->favouriteTargetOf !== null && $this->deaths !== 0
                && $this->favouriteTargetOf->getHitsPlayer($this) / $this->deaths > 0.45,
            Trophy::Fair              => $this->isFair(),
            default                   => false,
        };
    }

    /** @return array<int,HitView> */
    protected function loadHits(): array {
        $hits = [];
        foreach ($this->domain->hitsOnPlayers() as $hit) {
            $hits[$hit->target->vest] = new HitView($this->game->player($hit->target), $hit->count);
        }
        return $hits;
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
        foreach ($this->getHitsPlayers() as $hit) {
            if ($solo || $hit->playerTarget->color !== $this->color) {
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
}
