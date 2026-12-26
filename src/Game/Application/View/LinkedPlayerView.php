<?php

declare(strict_types=1);

namespace App\Game\Application\View;

use Lsr\Lg\Results\LaserMaxx\Evo5\BonusCounts;

/**
 * Stored players who are one person (the same user, else the same name and colour), shown as one, as the legacy
 * `LinkedPlayer` does: the numbers add up, the rest is the first player's.
 */
final class LinkedPlayerView extends PlayerView
{
    public int $score {
        get => $this->sum('score');
    }
    /** The legacy linked model never computes one */
    public int $skill {
        get => 0;
    }
    public int $shots {
        get => $this->sum('shots');
    }
    public int $accuracy {
        get => $this->shots === 0 ? 0 : (int) round(100 * $this->hits / $this->shots);
    }
    public int $hits {
        get => $this->sum('hits');
    }
    public int $deaths {
        get => $this->sum('deaths');
    }
    public int $hitsOther {
        get => $this->sum('hitsOther');
    }
    public int $hitsOwn {
        get => $this->sum('hitsOwn');
    }
    public int $deathsOther {
        get => $this->sum('deathsOther');
    }
    public int $deathsOwn {
        get => $this->sum('deathsOwn');
    }
    public ?int $tournamentPlayerId {
        get => null;
    }
    public int $shotPoints {
        get => $this->sum('shotPoints');
    }
    public int $scoreBonus {
        get => 0;
    }
    public int $scorePowers {
        get => $this->sum('scorePowers');
    }
    public int $scoreMines {
        get => $this->sum('scoreMines');
    }
    public int $scoreAccuracy {
        get => $this->sum('scoreAccuracy');
    }
    public int $ammoRest {
        get => $this->sum('ammoRest');
    }
    public int $minesHits {
        get => $this->sum('minesHits');
    }
    public ?BonusCounts $bonus {
        get {
            $total = null;
            foreach ($this->members as $member) {
                $bonus = $member->bonus;
                if ($bonus !== null) {
                    $total ??= new BonusCounts();
                    $total->agent += $bonus->agent;
                    $total->invisibility += $bonus->invisibility;
                    $total->machineGun += $bonus->machineGun;
                    $total->shield += $bonus->shield;
                }
            }
            return $total;
        }
    }

    /** @var list<int> The vests of the linked players */
    public array $vests {
        get => array_map(static fn (PlayerView $member): int => $member->vest, $this->members);
    }

    /** @param non-empty-list<PlayerView> $members */
    public function __construct(private readonly array $members) {
        parent::__construct($members[0]->domain, $members[0]->game, $members[0]->team);
    }

    public function getMines(): int {
        return array_sum(array_map(static fn (PlayerView $member): int => $member->getMines(), $this->members));
    }

    protected function loadHits(): array {
        $hits = [];
        foreach ($this->members as $member) {
            foreach ($member->getHitsPlayers() as $vest => $hit) {
                if (isset($hits[$vest])) {
                    $hits[$vest]->count += $hit->count;
                } else {
                    $hits[$vest] = new HitView($hit->playerTarget, $hit->count);
                }
            }
        }
        return $hits;
    }

    private function sum(string $property): int {
        $sum = 0;
        foreach ($this->members as $member) {
            $sum += $member->$property;
        }
        return $sum;
    }
}
