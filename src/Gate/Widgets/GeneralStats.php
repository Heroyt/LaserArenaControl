<?php

declare(strict_types=1);

namespace App\Gate\Widgets;

use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameIndex;
use App\Game\Application\Query\GameStatistics;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Application\View\PlayerView;
use App\GameModels\Game\Game;
use App\GameModels\Game\Player;
use App\Gate\GateGames;
use DateTimeImmutable;
use DateTimeInterface;

class GeneralStats implements WidgetInterface, WithGameIdsInterface
{
    use WithGameIds;
    use GeneralStatsData;

    /**
     * @var array{
     *     gameCount: int,
     *     teamCount: int,
     *     playerCount: int,
     *     topScores: array<Player|PlayerView>,
     *     topShots: Player|PlayerView|null,
     *     topHits: Player|PlayerView|null,
     *     topDeaths: Player|PlayerView|null,
     *     topAccuracy: Player|PlayerView|null,
     * }|null
     */
    private ?array $data = null; // @phpstan-ignore-line
    private ?string $hash = null;

    public function __construct(
        private readonly UnifiedGamesSwitch $unified,
        private readonly GameIndex          $index,
        private readonly GameStatistics     $statistics,
        private readonly StandingPlayers    $players,
    ) {
    }

    protected function unifiedIndex(): ?GameIndex {
        return $this->unified->enabled ? $this->index : null;
    }

    /**
     * @inheritDoc
     */
    public function getHash(?Game $game = null, ?DateTimeInterface $date = null, ?array $systems = []): string {
        if (isset($this->hash)) {
            return $this->hash;
        }
        $data = $this->getData($game, $date, $systems);
        $hash = $data['gameCount'] . $data['teamCount'] . $data['playerCount'];
        foreach ($data['topScores'] as $player) {
            $hash .= $player->name . $player->score;
        }
        $hash .= isset($data['topAccuracy']) ? $data['topAccuracy']->name . $data['topAccuracy']->accuracy : '';
        $hash .= isset($data['topShots']) ? $data['topShots']->name . $data['topShots']->shots : '';
        $hash .= isset($data['topHits']) ? $data['topHits']->name . $data['topHits']->hits : '';
        $hash .= isset($data['topDeaths']) ? $data['topDeaths']->name . $data['topDeaths']->deaths : '';
        $this->hash = md5($hash);
        return $this->hash;
    }

    /**
     * @inheritDoc
     */
    public function getData(?Game $game = null, ?DateTimeInterface $date = null, ?array $systems = []): array {
        if (isset($this->data)) {
            return $this->data;
        }

        if ($this->unified->enabled) {
            $day = $date ?? new DateTimeImmutable();
            $filter = new GameFilter(systems: GateGames::systems(array_values($systems ?? [])), from: $day, to: $day, finished: true);
            $this->data = $this->getUnifiedTopPlayersData(
                $this->statistics,
                $this->players,
                new GameFilter(systems: $filter->systems, from: $day, to: $day, finished: true, rankable: true),
                $this->statistics->totals($filter),
            );
            return $this->data;
        }

        $gameIdsAll = $this->getGameIds($date, $date, $systems);
        $gameIdsRankable = $this->getGameIds($date, $date, $systems, true);

        $this->data = $this->getTopPlayersData($gameIdsRankable, $gameIdsAll);
        return $this->data;
    }

    public function getTemplate(): string {
        return 'generalStats.latte';
    }

    public function getSettingsTemplate(): string {
        return '';
    }

    public function refresh(): static {
        $this->data = null;
        $this->hash = null;
        $this->gameIds['rankable'] = null;
        $this->gameIds['all'] = null;
        return $this;
    }
}
