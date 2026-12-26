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
    /** Null only for a game shown as loaded ({@see asLoaded()}) */
    public ?DateTimeInterface $start {
        get => $this->loadedAt === null ? $this->domain->start : null;
    }
    public ?DateTimeInterface $end {
        get => $this->loadedAt === null ? $this->domain->end : null;
    }
    public ?DateTimeInterface $importTime {
        get => $this->domain->importTime;
    }
    public ?DateTimeInterface $fileTime {
        get => $this->loadedAt ?? $this->domain->fileTime;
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
    /** Seconds a hit player is out for; the console's default when the result file did not say */
    public int $respawn {
        get => $this->domain->respawn ?? 5;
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

    /** @var ViewList<PlayerView> In the order of the game, the linked players last */
    public readonly ViewList $players;
    /** @var ViewList<TeamView> In the order of the game; of teams with one colour only the last, as the legacy models keep them */
    public readonly ViewList $teams;
    /** @var ViewList<PlayerView> By score, the best first */
    public ViewList $playersSorted {
        get {
            if ( ! isset($this->playersSorted)) {
                $players = $this->players->getAll();
                usort($players, static fn (PlayerView $a, PlayerView $b): int => $b->score <=> $a->score);
                $this->playersSorted = new ViewList($players);
            }
            return $this->playersSorted;
        }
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

    /** @var array<int,PlayerView> The stored players by vest; the teams hold these, also the linked ones */
    private array $playersByVest = [];

    /** @var array<string,PlayerView|null> */
    private array $bests = [];

    private ?MusicMode $music = null;

    private ?DateTimeInterface $loadedAt = null;

    public function __construct(
        public readonly Game      $domain,
        public readonly ?ModeView $mode,
    ) {
        $teams = $teamsByColor = [];
        $lostColours = null;
        foreach ($domain->teams() as $team) {
            $color = $team->color;
            if ($color === null) {
                $lostColours ??= self::lostColours($domain);
                $color = array_shift($lostColours) ?? 0;
            }
            $teams[spl_object_id($team)] = $teamsByColor[$color] = new TeamView($team, $this, $color);
        }
        foreach ($domain->players() as $player) {
            $team = $player->team === null ? null : $teams[spl_object_id($player->team)];
            $view = new PlayerView($player, $this, $team);
            $team?->addPlayer($view);
            $this->playersByVest[$player->vest] = $view;
        }
        $this->teams = new ViewList(array_values($teamsByColor));
        $this->players = $this->linkPlayers();
    }

    /** The shown player of the vest; of linked players the first one's vest finds them */
    public function getVestPlayer(int|string $vest): ?PlayerView {
        return array_find($this->players->getAll(), static fn (PlayerView $player): bool => $player->vest === (int) $vest);
    }

    /** The view of a stored player of this game */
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
     * The best of the players shown, as the legacy model finds them.
     *
     * @param string $property One of the keys of {@see getBestsFields()}
     */
    public function getBestPlayer(string $property): ?PlayerView {
        return array_key_exists($property, $this->bests) ? $this->bests[$property] : $this->bests[$property] = $this->findBest($property);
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
        return $this->loadedAt === null && $this->domain->isFinished(new DateTimeImmutable());
    }

    /** Whether the game has started, its preparation included */
    public function isStarted(): bool {
        return $this->loadedAt === null && $this->domain->isStarted(new DateTimeImmutable());
    }

    /** Minutes from the start of a finished game to its end, 0 before that */
    public function getRealGameLength(): float {
        if ($this->start === null || $this->end === null || ! $this->isFinished()) {
            return 0;
        }
        $diff = $this->start->diff($this->end);
        return (($diff->h * 3600) + ($diff->i * 60) + $diff->s) / 60;
    }

    /** @return array<string,mixed> */
    public function getMeta(): array {
        return $this->domain->meta;
    }

    /** Changes the loaded game only */
    public function setMetaValue(string $key, mixed $value): static {
        $this->domain->meta[$key] = $value;
        return $this;
    }

    /**
     * Shows a finished game as loaded into the console again, at the given time: without a start and an end, as the
     * gate holds a game loaded to be played again. Changes this view only.
     */
    public function asLoaded(DateTimeInterface $fileTime): static {
        $this->loadedAt = $fileTime;
        return $this;
    }

    /**
     * The colours of the teams the migration left without one, the second team of a colour (`meta.legacy.duplicateColours`).
     *
     * @return list<int> In the order of the teams, which is the order of their legacy ids
     */
    private static function lostColours(Game $game): array {
        $legacy = $game->meta['legacy'] ?? null;
        /** @var list<array{legacyId:int,color:int,keptColour:bool}> $duplicates */
        $duplicates = is_array($legacy) ? ($legacy['duplicateColours'] ?? []) : [];
        usort($duplicates, static fn (array $a, array $b): int => $a['legacyId'] <=> $b['legacyId']);
        $colours = [];
        foreach ($duplicates as $team) {
            if ( ! $team['keptColour']) {
                $colours[] = $team['color'];
            }
        }
        return $colours;
    }

    private function findBest(string $property): ?PlayerView {
        if ($property === 'mines' && ! $this->isMinesOn()) {
            return null;
        }
        $players = $this->players->getAll();
        if ($property === 'hitsOwn' || $property === 'deathsOwn') {
            $players = array_values(array_filter($players, static fn (PlayerView $player): bool => $player->$property > 0));
        }
        $value = static fn (PlayerView $player): int => $property === 'mines' ? $player->getMines() : $player->$property;
        // The fewest shots are the best, the most of everything else; of equal ones the first
        usort($players, static fn (PlayerView $a, PlayerView $b): int => $property === 'shots' ? $value($a) <=> $value($b) : $value($b) <=> $value($a));
        return $players[0] ?? null;
    }

    /**
     * The players shown: stored players with the same name and colour are one person, as the legacy models link them on
     * load (`WithLinkedPlayers::linkPlayers()`; it asks for a `userId` they do not have, so a user never links). The hits
     * of everyone on a linked person are then counted the way the legacy models count them, which every screen shows.
     *
     * @return ViewList<PlayerView>
     */
    private function linkPlayers(): ViewList {
        $persons = [];
        foreach ($this->playersByVest as $player) {
            $persons[$player->name . '_' . $player->color][] = $player;
        }
        if (count($persons) === count($this->playersByVest)) {
            return new ViewList(array_values($this->playersByVest));
        }

        $alone = $linked = $linkedVests = [];
        foreach ($persons as $members) {
            if (count($members) === 1) {
                $alone[$members[0]->vest] = $members[0];
                continue;
            }
            $linked[] = $person = new LinkedPlayerView($members);
            foreach ($person->vests as $vest) {
                $linkedVests[$vest] = $person->vests;
            }
        }
        $players = [...array_values(array_intersect_key($this->playersByVest, $alone)), ...$linked];

        $sorted = $players;
        usort($sorted, static fn (PlayerView $a, PlayerView $b): int => $b->score <=> $a->score);
        foreach ($sorted as $order => $player) {
            $player->setPosition($order + 1);
        }

        // A hit on any vest of a person counts the person's other vests in, one after another, so a later one counts
        // the earlier ones again
        foreach ($players as $player) {
            $hits = $player->getHitsPlayers();
            foreach ($hits as $vest => $hit) {
                foreach ($linkedVests[$vest] ?? [] as $other) {
                    if ($other !== $vest) {
                        $hit->count += $hits[$other]->count ?? 0;
                    }
                }
            }
        }

        return new ViewList($players);
    }
}
