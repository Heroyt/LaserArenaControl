<?php

declare(strict_types=1);

namespace App\Gate\Widgets;

use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameIndex;
use App\Game\Application\Query\GameStatistics;
use App\Game\Application\Query\PlayerValue;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Application\View\PlayerView;
use App\GameModels\Factory\PlayerFactory;
use App\GameModels\Game\Game;
use App\GameModels\Game\Player;
use App\GameModels\Game\Team;
use App\Gate\GateGames;
use DateTimeImmutable;
use DateTimeInterface;
use Throwable;

class TopPlayerSkills implements WidgetInterface, WithGameIdsInterface
{
    use WithGameIds;

    private ?string $hash = null;

    /**
     * @var array<Player|PlayerView>
     * @phpstan-ignore missingType.generics
     */
    private ?array $topPlayers = null;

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

    public function refresh(): static {
        $this->hash = null;
        $this->topPlayers = null;
        $this->setGameIds(null);
        return $this;
    }

    /**
     * @template T of Team
     * @template P of Player
     * @template G of Game<T,P>
     * @param  G|null  $game
     * @param  DateTimeInterface|null  $date
     * @param  string[]|null  $systems
     * @return array{topPlayers: P[]}
     * @throws Throwable
     */
    public function getData(?Game $game = null, ?DateTimeInterface $date = null, ?array $systems = []): array {
        /** @phpstan-ignore return.type */
        return [
            'topPlayers' => $this->getTopPlayers($date, $systems),
        ];
    }

    /**
     * @param  string[]|null  $systems
     * @return array<Player|PlayerView>
     * @throws Throwable
     * @phpstan-ignore missingType.generics
     */
    private function getTopPlayers(?DateTimeInterface $date = null, ?array $systems = []): array {
        if ( ! isset($this->topPlayers) && $this->unified->enabled) {
            $this->topPlayers = $this->getUnifiedTopPlayers($date ?? new DateTimeImmutable(), $systems);
        }
        if ( ! isset($this->topPlayers)) {
            $this->topPlayers = [];
            $gameIds = $this->getGameIds(rankableOnly: true);
            if ( ! empty($gameIds)) {
                $topScores = PlayerFactory::queryPlayers($gameIds)
                    ->orderBy('[skill]')
                    ->desc()
                    ->limit(10)
                    ->fetchAssoc('name', cache: false);
            } else {
                $q = PlayerFactory::queryPlayersWithGames()->where(
                    'DATE([start]) = %d AND [end] IS NOT NULL',
                    $date ?? new DateTimeImmutable(),
                )->orderBy('[skill]')->desc()->limit(10);
                if ( ! empty($systems)) {
                    $q->where('[system] IN %in', $systems);
                }
                $topScores = $q->fetchAssoc('name', cache: false);
            }

            if ( ! empty($topScores)) {
                foreach ($topScores as $score) {
                    $player = PlayerFactory::getById(
                        (int)$score->id_player,
                        ['system' => (string)$score->system],
                    );
                    if ($player !== null) {
                        $this->topPlayers[] = $player;
                    }
                }
            }
        }
        return $this->topPlayers;
    }

    /**
     * Of the ten best skills of the day's rankable games, one per name; without rankable games, of all of the day's.
     *
     * @param  string[]|null  $systems
     * @return list<PlayerView>
     * @throws Throwable
     */
    private function getUnifiedTopPlayers(DateTimeInterface $day, ?array $systems): array {
        $filter = static fn (?bool $rankable): GameFilter => new GameFilter(
            systems : GateGames::systems(array_values($systems ?? [])),
            from    : $day,
            to      : $day,
            finished: true,
            rankable: $rankable,
        );
        $standings = $this->statistics->top($filter(true), PlayerValue::Skill, 10)
            ?: $this->statistics->top($filter(null), PlayerValue::Skill, 10);
        $names = [];
        foreach ($standings as $standing) {
            $names[$standing->name] ??= $standing;
        }

        return array_values($this->players->of($names));
    }

    /**
     * @inheritDoc
     */
    public function getHash(?Game $game = null, ?DateTimeInterface $date = null, ?array $systems = []): string {
        if ( ! isset($this->hash)) {
            $data = '';
            foreach ($this->getData($game, $date, $systems)['topPlayers'] as $player) {
                $data .= $player->name . $player->skill;
            }
            $this->hash = md5($data);
        }
        return $this->hash;
    }

    public function getTemplate(): string {
        return 'topPlayerSkills.latte';
    }

    public function getSettingsTemplate(): string {
        return '';
    }
}
