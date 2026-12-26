<?php

declare(strict_types=1);

namespace App\Game\Application\View;

use App\GameModels\Game\Lasermaxx\Game as LegacyLaserMaxxGame;
use App\GameModels\Game\PlayerTrophy;
use App\Models\GameGroup;
use App\Models\MusicMode;
use DateTimeImmutable;
use DateTimeInterface;
use Lsr\Helpers\Tools\Strings;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\Player;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Game\Timing;
use Lsr\LgDomain\Trophy\Trophy;
use Lsr\LgDomain\Trophy\TrophyCalculator;

/**
 * A game of the unified tables as templates and screens read it: with the member names of the legacy game models, so one
 * template shows either of them until the legacy models go away. Built by {@see GameViews}.
 */
class GameView
{
    public const string SYSTEM = '';

    public int $id {
        get => $this->domain->id ?? 0;
    }
    public System $system {
        get => $this->domain->system;
    }
    public string $code {
        get => $this->domain->code;
    }
    public DateTimeInterface $start {
        get => $this->domain->start;
    }
    public ?DateTimeInterface $end {
        get => $this->domain->end;
    }
    public ?DateTimeInterface $importTime {
        get => $this->domain->importTime;
    }
    public ?DateTimeInterface $fileTime {
        get => $this->domain->fileTime;
    }
    public ?Timing $timing {
        get => $this->domain->timing;
    }
    public ?int $fileNumber {
        get => $this->domain->fileNumber;
    }
    public ?string $resultsFile {
        get => $this->domain->resultsFile;
    }
    public string $modeName {
        get => $this->domain->modeName ?? '';
    }
    public GameModeType $gameType {
        get => GameModeType::from($this->domain->type->value);
    }
    public bool $sync {
        get => $this->domain->syncedAt !== null;
    }
    /** The console's default when the result file did not say */
    public int $lives {
        get => $this->domain->lives ?? 9999;
    }
    public int $ammo {
        get => $this->domain->ammo ?? 9999;
    }
    public int $playerCount {
        get => $this->players->count();
    }

    /** @var ViewList<PlayerView> In the order of the game */
    public readonly ViewList $players;
    /** @var ViewList<TeamView> In the order of the game */
    public readonly ViewList $teams;
    /** @var ViewList<PlayerView> By score, the best first */
    public ViewList $playersSorted {
        get => $this->playersSorted ??= new ViewList(array_map($this->player(...), $this->domain->playersSorted()));
    }
    /** @var ViewList<TeamView> By score with the bonus, the best first */
    public ViewList $teamsSorted {
        get {
            if ( ! isset($this->teamsSorted)) {
                $teams = $this->teams->getAll();
                usort($teams, static fn (TeamView $a, TeamView $b): int => $b->getScore() <=> $a->getScore());
                $this->teamsSorted = new ViewList($teams);
            }
            return $this->teamsSorted;
        }
    }

    /** @var array<int,PlayerView> By vest */
    private array $playersByVest = [];

    private ?MusicMode $music = null;

    public function __construct(
        public readonly Game      $domain,
        public readonly ?ModeView $mode,
    ) {
        $teams = $players = [];
        foreach ($domain->teams() as $team) {
            $teams[spl_object_id($team)] = new TeamView($team, $this);
        }
        foreach ($domain->players() as $player) {
            $team = $player->team === null ? null : $teams[spl_object_id($player->team)];
            $view = new PlayerView($player, $this, $team);
            $team?->addPlayer($view);
            $players[] = $this->playersByVest[$player->vest] = $view;
        }
        $this->players = new ViewList($players);
        $this->teams = new ViewList(array_values($teams));
    }

    /** The view of a player of this game */
    public function player(Player $player): PlayerView {
        return $this->playersByVest[$player->vest];
    }

    /** @return array<int,string> */
    public static function getTeamColors(): array {
        // LAC's systems are all LaserMaxx ones; static, as on the legacy models
        return static::SYSTEM === '' ? [] : LegacyLaserMaxxGame::getTeamColors();
    }

    public function getGroup(): ?GameGroup {
        return $this->domain->groupId === null ? null : GameGroup::get($this->domain->groupId);
    }

    /** Templates call it on the legacy models; a view has its teams from the start */
    public function loadTeams(): void {
    }

    public function getMusic(): ?MusicMode {
        return $this->music ??= $this->domain->musicId === null ? null : MusicMode::get($this->domain->musicId);
    }

    public function getMaxScore(): int {
        return $this->playersSorted->first()->score ?? 0;
    }

    public function getMinScore(): int {
        return $this->playersSorted->last()->score ?? 0;
    }

    public function isMinesOn(): bool {
        return $this->domain->isMinesOn();
    }

    /**
     * @param string $property One of the keys of {@see getBestsFields()}
     */
    public function getBestPlayer(string $property): ?PlayerView {
        $player = new TrophyCalculator()->bestPlayer($this->domain, Trophy::from($property));
        return $player === null ? null : $this->player($player);
    }

    /**
     * The "bests" the game's mode shows, with their translated names.
     *
     * @return array<string,string>
     */
    public function getBestsFields(): array {
        $keys = [];
        foreach (['hits', 'deaths', 'score', 'accuracy', 'shots', 'miss'] as $key) {
            $setting = Strings::toCamelCase('best_' . $key);
            if ($this->mode->settings->$setting ?? true) {
                $keys[] = $key;
            }
        }
        if ($this->mode !== null && $this->domain->system->isLaserMaxx()) {
            if ($this->mode->isTeam()) {
                if ($this->mode->settings->bestHitsOwn) {
                    $keys[] = 'hitsOwn';
                }
                if ($this->mode->settings->bestDeathsOwn) {
                    $keys[] = 'deathsOwn';
                }
            }
            if ($this->mode->settings->bestMines && $this->mode->settings->mines && $this->isMinesOn()) {
                $keys[] = 'mines';
            }
        }
        $names = PlayerTrophy::getFields();
        $fields = [];
        foreach ($keys as $key) {
            $fields[$key] = $names[$key]['name'];
        }
        return $fields;
    }

    /** Whether the game is over and imported */
    public function isFinished(): bool {
        return $this->domain->isFinished(new DateTimeImmutable());
    }
}
