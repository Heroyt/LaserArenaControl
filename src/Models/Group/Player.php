<?php

declare(strict_types=1);

namespace App\Models\Group;

use App\GameModels\Game\Game;
use App\GameModels\Game\GameModes\AbstractMode;
use App\GameModels\Game\Player as GamePlayer;
use App\GameModels\Game\Team;
use JsonSerializable;
use Lsr\Lg\Results\Interface\Models\GroupPlayerInterface;

/**
 * Wrapper class to aggregate values from multiple player instances
 *
 * @method string getTeamColor()
 * @method string getColor()
 */
class Player implements JsonSerializable, GroupPlayerInterface
{
    use PlayerAggregate;

    public string $name = '';

    /** @var PlayerModeAggregate[] $gameModes */
    public array $gameModes = [];

    /**
     * @template P of GamePlayer
     * @param  P  $player
     */
    public function __construct(
        public readonly string                 $asciiName,
        public readonly GamePlayer|FirstPlayer $player,
    ) {
    }

    /**
     * The players by their skill over the group, the best first; the player each one wraps takes the group's skill and
     * most used vest.
     *
     * @param array<string, self> $players
     *
     * @return array<string, self>
     */
    public static function ranked(array $players): array {
        foreach ($players as $player) {
            $player->player->skill = $player->getSkill();
            $player->player->vest = $player->getFavouriteVest();
        }
        uasort($players, static fn (self $a, self $b): int => $b->getSkill() - $a->getSkill());
        return $players;
    }

    /**
     * @template P of GamePlayer
     * @template T of Team
     * @template G of Game<T,P>
     * @param  P  $player
     * @param  G|null  $game
     * @return void
     */
    public function addGame(GamePlayer $player, ?Game $game = null): void {
        if ( ! isset($game)) {
            $game = $player->game;
        }

        $this->addResult(
            $player->name,
            $player->skill,
            $player->accuracy,
            $player->score,
            $player->hits,
            $player->deaths,
            $player->shots,
            $player->vest,
            $game->code,
            $game->mode,
        );
    }

    /** What the player did in one game; a game counted already is left out. */
    public function addResult(
        string        $name,
        int           $skill,
        int           $accuracy,
        int           $score,
        int           $hits,
        int           $deaths,
        int           $shots,
        int|string    $vest,
        string        $code,
        ?AbstractMode $mode,
    ): void {
        // Prevent duplicate adding
        if (in_array($code, $this->gameCodes, true)) {
            return;
        }

        $this->playCount++;

        // Check name
        if ($this->name === $this->asciiName && $name !== $this->asciiName) {
            $this->name = $name; // Prefer non-ascii (with diacritics) names
        }

        // Add values
        $this->skills[] = $skill;
        $this->accuracies[] = $accuracy;
        $this->scores[] = $score;
        $this->hits[] = $hits;
        $this->deaths[] = $deaths;
        $this->accuracies[] = $accuracy;
        $this->shots[] = $shots;

        // Add vest
        if ( ! isset($this->vests[$vest])) {
            $this->vests[$vest] = 0;
        }
        $this->vests[$vest]++;

        // Add aggregate values for game mode
        if (isset($mode->id)) {
            if ( ! isset($this->gameModes[$mode->id])) {
                $this->gameModes[$mode->id] = new PlayerModeAggregate($mode);
            }
            $this->gameModes[$mode->id]->addResult($skill, $accuracy, $score, $hits, $deaths, $shots, $vest, $code);
        }

        // Log game code
        $this->gameCodes[] = $code;
    }

    /**
     * @param  string  $name
     * @param  array<int, mixed>  $arguments
     *
     * @return mixed
     */
    public function __call($name, $arguments): mixed {
        return $this->player->$name(...$arguments);
    }

    /**
     * @param  string  $name
     *
     * @return mixed
     */
    public function __get($name): mixed {
        return $this->player->$name;
    }

    /**
     * @param  string  $name
     * @param  mixed  $value
     *
     * @return void
     */
    public function __set($name, $value): void {
        $this->player->$name = $value;
    }

    /**
     * @param  string  $name
     *
     * @return bool
     */
    public function __isset($name): bool {
        return isset($this->player->$name);
    }

    /**
     * @param  int[]  $modeIds
     *
     * @return int
     */
    public function getModesSumShots(array $modeIds): int {
        $sum = 0;
        foreach ($modeIds as $id) {
            if (isset($this->gameModes[$id])) {
                $sum += $this->gameModes[$id]->getSumShots();
            }
        }
        return $sum;
    }

    /**
     * @param  int[]  $modeIds
     *
     * @return float
     */
    public function getModesAverageShots(array $modeIds): float {
        $sum = 0;
        $count = 0;
        foreach ($modeIds as $id) {
            if (isset($this->gameModes[$id])) {
                $sum += $this->gameModes[$id]->getSumShots();
                $count += count($this->gameModes[$id]->shots);
            }
        }
        if ($count === 0) {
            return 0;
        }
        return $sum / $count;
    }

    /**
     * @param  int[]  $modeIds
     *
     * @return float
     */
    public function getModesAverageAccuracy(array $modeIds): float {
        $sumHits = 0;
        $sumShots = 0;
        foreach ($modeIds as $id) {
            if (isset($this->gameModes[$id])) {
                $sumHits += $this->gameModes[$id]->getSumHits();
                $sumShots += $this->gameModes[$id]->getSumShots();
            }
        }
        if ($sumShots === 0) {
            return 0;
        }
        return round(100 * $sumHits / $sumShots);
    }

    /**
     * @param  int[]  $modeIds
     *
     * @return float
     */
    public function getModesAverageHits(array $modeIds): float {
        $sum = 0;
        $count = 0;
        foreach ($modeIds as $id) {
            if (isset($this->gameModes[$id])) {
                $sum += $this->gameModes[$id]->getSumHits();
                $count += count($this->gameModes[$id]->hits);
            }
        }
        if ($count === 0) {
            return 0;
        }
        return $sum / $count;
    }

    /**
     * @param  int[]  $modeIds
     *
     * @return float
     */
    public function getModesAverageDeaths(array $modeIds): float {
        $sum = 0;
        $count = 0;
        foreach ($modeIds as $id) {
            if (isset($this->gameModes[$id])) {
                $sum += $this->gameModes[$id]->getSumDeaths();
                $count += count($this->gameModes[$id]->deaths);
            }
        }
        if ($count === 0) {
            return 0;
        }
        return $sum / $count;
    }

    /**
     * @param  int[]  $modeIds
     *
     * @return int
     */
    public function getModesSumScore(array $modeIds): int {
        $sum = 0;
        foreach ($modeIds as $id) {
            if (isset($this->gameModes[$id])) {
                $sum += $this->gameModes[$id]->getSumScore();
            }
        }
        return $sum;
    }

    /**
     * @param  int[]  $modeIds
     *
     * @return float
     */
    public function getModesAverageScore(array $modeIds): float {
        $sum = 0;
        $count = 0;
        foreach ($modeIds as $id) {
            if (isset($this->gameModes[$id])) {
                $sum += $this->gameModes[$id]->getSumScore();
                $count += count($this->gameModes[$id]->scores);
            }
        }
        if ($count === 0) {
            return 0;
        }
        return $sum / $count;
    }

    /**
     * @param  int[]  $modeIds
     *
     * @return int
     */
    public function getModesSkill(array $modeIds): int {
        $sum = 0;
        $count = 0;
        foreach ($modeIds as $id) {
            if (isset($this->gameModes[$id])) {
                $sum += array_sum($this->gameModes[$id]->skills);
                $count += count($this->gameModes[$id]->shots);
            }
        }
        if ($count === 0) {
            return 0;
        }
        return (int) round($sum / $count);
    }

    /**
     * @param  int[]  $modeIds
     *
     * @return int|string
     */
    public function getModesFavouriteVest(array $modeIds): int|string {
        $vests = [];
        foreach ($modeIds as $id) {
            if (isset($this->gameModes[$id])) {
                foreach ($this->gameModes[$id]->vests as $vest => $count) {
                    if ( ! isset($vests[$vest])) {
                        $vests[$vest] = 0;
                    }
                    $vests[$vest] += $count;
                }
            }
        }

        arsort($vests);
        return array_key_first($vests) ?? 1;
    }

    /**
     * @param  int[]  $modeIds
     *
     * @return float
     */
    public function getModesKd(array $modeIds): float {
        $sum = 0;
        $sumDeath = 0;
        foreach ($modeIds as $id) {
            if (isset($this->gameModes[$id])) {
                $sum += $this->gameModes[$id]->getSumHits();
                $sumDeath += $this->gameModes[$id]->getSumDeaths();
            }
        }
        return $sum / ($sumDeath === 0 ? 1 : $sumDeath);
    }

    /**
     * @param  int[]  $modeIds
     *
     * @return int
     */
    public function getModesSumHits(array $modeIds): int {
        $sum = 0;
        foreach ($modeIds as $id) {
            if (isset($this->gameModes[$id])) {
                $sum += $this->gameModes[$id]->getSumHits();
            }
        }
        return $sum;
    }

    /**
     * @param  int[]  $modeIds
     *
     * @return int
     */
    public function getModesSumDeaths(array $modeIds): int {
        $sum = 0;
        foreach ($modeIds as $id) {
            if (isset($this->gameModes[$id])) {
                $sum += $this->gameModes[$id]->getSumDeaths();
            }
        }
        return $sum;
    }

    /**
     * @param  int[]  $modeIds
     *
     * @return int
     */
    public function getModesPlayCount(array $modeIds): int {
        $sum = 0;
        foreach ($modeIds as $id) {
            if (isset($this->gameModes[$id])) {
                $sum += $this->gameModes[$id]->playCount;
            }
        }
        return $sum;
    }

    /**
     * @return array<string,mixed>
     */
    public function jsonSerialize(): array {
        $data = get_object_vars($this);
        $data['player'] = [
            'id'    => $this->player->id,
            'name'  => $this->player->name,
            'skill' => $this->player->skill,
            'vest'  => $this->player->vest,
        ];
        $data['skill'] = $this->getSkill();
        $data['avgSkill'] = $this->getSkill();
        $data['vest'] = $this->getFavouriteVest();
        $data['hits'] = $this->getAverageHits();
        $data['deaths'] = $this->getAverageDeaths();
        $data['accuracy'] = $this->getAverageAccuracy();
        return $data;
    }
}
