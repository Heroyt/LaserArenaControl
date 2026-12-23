<?php

declare(strict_types=1);

namespace Tests\Support\Golden;

use App\GameModels\Game\Game;
use App\GameModels\Game\Lasermaxx\Player as LaserMaxxPlayer;
use App\GameModels\Game\Player;
use App\GameModels\Game\PlayerTrophy;
use App\GameModels\Game\Team;
use App\Services\LaserLiga\LigaApi;
use BackedEnum;
use Countable;
use DateTimeInterface;
use Lsr\Lg\Results\Collections\AbstractCollection;
use Lsr\Lg\Results\Exception\ResultsParseException;
use Lsr\Lg\Results\Interface\Models\GameInterface;
use Lsr\Lg\Results\Interface\Models\GameModeInterface;
use Lsr\Lg\Results\Interface\Models\PlayerInterface;
use Lsr\Lg\Results\Interface\Models\TeamInterface;
use Lsr\Orm\Model;
use ReflectionObject;
use ReflectionProperty;
use Symfony\Component\Serializer\Serializer;
use UnitEnum;

/**
 * Everything a player or a LaserLiga user can see about a game, computed from the contents of one `.game` file.
 *
 * No database and no network are used. The few inputs that normally come from the database or from the clock are
 * pinned (see the README next to the fixtures): game mode rows ({@see GoldenGameModes}), regression models
 * ({@see FixedRegressionStatCalculator}), entity ids, the game code and the file modification time.
 *
 * The LaserLiga payload is produced by the very serializer call of {@see LigaApi::syncGames()}
 * (`serialize(['system' => ..., 'games' => [...]], 'json')`) with the application's own serializer service. The rest
 * of `syncGames()` (HTTP calls, user lookups, extensions) is not part of the payload and is not run.
 */
final readonly class GoldenSnapshot
{
    /** Number of decimals floats are rounded to in the snapshot. */
    public const int FLOAT_PRECISION = 4;
    /** Pinned modification time of every fixture file (2023-11-14 22:13:20 UTC). */
    public const int FILE_MTIME = 1_700_000_000;

    public function __construct(
        private Serializer $serializer,
    ) {
    }

    /**
     * @return array<string,mixed> JSON-ready, key order is part of the format
     */
    public function build(string $fixtureName, string $contents): array {
        $snapshot = [
            'fixture' => $fixtureName,
            'console' => $this->console($contents),
            'system'  => $this->system($contents),
        ];
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            // What the parser and the models complain about is part of their behaviour. Deprecations depend on the
            // PHP version, not on the code under test: they are swallowed.
            if (($level & (E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE)) !== 0) {
                $warnings[] = $message;
            }
            return true;
        });
        try {
            $snapshot += $this->results($snapshot['system'], $fixtureName, $contents);
        } catch (ResultsParseException $e) {
            $snapshot['error'] = ['class' => $e::class, 'message' => $this->firstLine($e->getMessage())];
        } finally {
            restore_error_handler();
        }
        if ($warnings !== []) {
            $snapshot['warnings'] = array_values(array_unique($warnings));
        }
        // Property order of a model depends on when its lazy properties got initialised: sort the keys, the order of
        // the lists (teams by colour, players by vest) is kept.
        foreach (['parsed', 'trophies', 'recalculated', 'ligaPayload'] as $section) {
            if (isset($snapshot[$section])) {
                $snapshot[$section] = $this->sortKeys($snapshot[$section]);
            }
        }
        return $this->round($snapshot);
    }

    /**
     * @return array<string,mixed>
     * @throws ResultsParseException
     */
    private function results(string $system, string $fixtureName, string $contents): array {
        $imported = $this->parse($system, $fixtureName, $contents);
        $snapshot = ['parsed' => $this->describeGame($imported)];

        // LigaApi::syncGames() drops games that are not finished (and the import does not save them).
        $snapshot['finished'] = $imported->isFinished();
        if ( ! $snapshot['finished']) {
            return $snapshot;
        }

        // What the import does before the game is synced: calculate the skills. The file scores are kept.
        $imported->calculateSkills();
        $snapshot['trophies'] = $this->trophies($imported);

        // What "recalculate scores" does: the scores and positions are computed again from hits, deaths and shots.
        $recalculated = $this->parse($system, $fixtureName, $contents);
        $recalculated->recalculateScores();
        $recalculated->calculateSkills();
        $snapshot['recalculated'] = $this->describeRecalculation($recalculated);

        $snapshot['ligaPayload'] = $this->payload($imported);
        return $snapshot;
    }

    /**
     * Parse errors carry the whole file in their message: keep the first line.
     */
    private function firstLine(string $message): string {
        return trim(strtok($message, "\r\n") ?: '');
    }

    /**
     * @return array<string,mixed>|null
     */
    private function console(string $contents): ?array {
        if (preg_match('/SITE\{([^,}]*),([^,}]*),([^}]*)\}#/', $contents, $m) !== 1) {
            return null;
        }
        return ['site' => (int) $m[1], 'version' => trim($m[2]), 'name' => trim($m[3])];
    }

    /**
     * @return 'evo5'|'evo6'
     */
    private function system(string $contents): string {
        // The very test of Evo6ResultsParser::checkFile(), which would read the file again when the contents are empty
        return preg_match('/SITE\{.*EVO-6 MAXX\}#/', $contents) === 1 ? 'evo6' : 'evo5';
    }

    /**
     * The parsed game as the golden files see it: the input of the domain import comparison too.
     *
     * @return Game<*, *>
     * @throws ResultsParseException
     */
    public function parse(string $system, string $fixtureName, string $contents): Game {
        $parser = ParserFactory::create($system, new GoldenGameModes());
        $parser->setSource($fixtureName, $contents, self::FILE_MTIME);
        $game = $parser->parse();
        assert($game instanceof Game);
        // The harness' player class only differs in not reading hits from the database: report the application's.
        /** @var class-string<Player<*, *>> $playerClass */
        $playerClass = get_parent_class($game->playerClass) ?: $game->playerClass;
        $game->playerClass = $playerClass;

        // Values that the database or the clock would give.
        $game->code = $game::getCodePrefix() . substr(md5($fixtureName), 0, 13);
        $game->id = 1;
        $calculator = new FixedRegressionStatCalculator();
        $calculatorProperty = new ReflectionProperty(LaserMaxxPlayer::class, 'calculator');
        $id = 0;
        foreach ($game->teams->getAll() as $team) {
            $team->id = ++$id;
        }
        $id = 0;
        foreach ($game->players->getAll() as $player) {
            $player->id = ++$id;
            $calculatorProperty->setValue($player, $calculator);
        }
        // A game loaded from the database knows the players of each team; the parser only sets Player::$team.
        foreach ($game->players->getAll() as $player) {
            $player->team?->players->add($player);
        }
        return $game;
    }

    /**
     * @return array<string,mixed>
     * @param  Game<*, *>  $game
     */
    private function describeGame(Game $game): array {
        $data = $this->values($game);
        unset($data['code'], $data['id'], $data['sync']);
        $data['mode'] = [
            'name'  => $game->mode?->name,
            'type'  => $game->mode?->type->value,
            'class' => $game->mode !== null ? $game->mode::class : null,
        ];
        $data['meta'] = $game->getMeta();
        $data['teams'] = [];
        foreach ($this->teamsByColor($game) as $team) {
            $data['teams'][] = $this->describeTeam($team);
        }
        $data['players'] = [];
        foreach ($this->playersByVest($game) as $player) {
            $data['players'][] = $this->describePlayer($player);
        }
        return $data;
    }

    /**
     * @return array<string,mixed>
     * @param  Team<*, *>  $team
     */
    private function describeTeam(Team $team): array {
        $data = $this->values($team);
        unset($data['id']);
        $vests = array_map(static fn (Player $player) => $player->vest, $team->players->getAll());
        sort($vests);
        $data['players'] = $vests;
        return $data;
    }

    /**
     * @return array<string,mixed>
     * @param  Player<*, *>  $player
     */
    private function describePlayer(Player $player): array {
        $data = $this->values($player);
        unset($data['id'], $data['skill']);
        $data['team'] = $player->team?->color;
        $data['hitPlayers'] = $this->hits($player);
        return $data;
    }

    /**
     * Hits matrix row: target vest => number of hits (zeros left out).
     *
     * @return array<int|string,int>
     * @param  Player<*, *>  $player
     */
    private function hits(Player $player): array {
        $hits = [];
        foreach ($player->hitPlayers ?? [] as $hit) {
            if ($hit->count !== 0) {
                $hits[$hit->playerTarget->vest] = $hit->count;
            }
        }
        ksort($hits);
        return $hits;
    }

    /**
     * @return array<string,mixed>
     * @param  Game<*, *>  $game
     */
    private function describeRecalculation(Game $game): array {
        $teams = [];
        foreach ($this->teamsByColor($game) as $team) {
            $teams[] = ['color' => $team->color, 'score' => $team->score, 'position' => $team->position];
        }
        $players = [];
        foreach ($this->playersByVest($game) as $player) {
            $players[] = [
                'vest'       => $player->vest,
                'score'      => $player->score,
                'position'   => $player->position,
                'skill'      => $player->skill,
                'skillParts' => $player->getSkillParts(),
            ];
        }
        return ['teams' => $teams, 'players' => $players];
    }

    /**
     * Trophies per player (by their stable keys) and the best player of every classic "best" category.
     *
     * @return array<string,mixed>
     * @param  Game<*, *>  $game
     */
    private function trophies(Game $game): array {
        $players = [];
        foreach ($this->playersByVest($game) as $player) {
            $trophy = new PlayerTrophy($player);
            $fields = PlayerTrophy::getFields();
            $one = array_search($trophy->getOne(), $fields, true);
            $players[] = [
                'vest'  => $player->vest,
                'main'  => $one === false ? null : $one,
                'all'   => array_keys($trophy->getAll()),
            ];
        }
        $bests = [];
        $first = $game->players->getAll()[array_key_first($game->players->getAll())] ?? null;
        if ($first instanceof LaserMaxxPlayer) {
            foreach ($first::CLASSIC_BESTS as $property) {
                $bests[$property] = $game->getBestPlayer($property)?->vest;
            }
        }
        return ['players' => $players, 'bests' => $bests];
    }

    /**
     * The request body of `LigaApi::syncGames()`.
     *
     * @return array<string,mixed>
     * @param  Game<*, *>  $game
     */
    private function payload(Game $game): array {
        $json = $this->serializer->serialize(['system' => $game::SYSTEM, 'games' => [$game]], 'json');
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Public, initialised, plain-data properties of a model (no relations, no computed or database-backed hooks).
     *
     * @return array<string,mixed>
     */
    private function values(object $model): array {
        $data = [];
        foreach (new ReflectionObject($model)->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic() || $property->isVirtual() || $property->hasHooks()) {
                continue;
            }
            if ( ! $property->isInitialized($model)) {
                continue;
            }
            $value = $this->plain($property->getValue($model));
            if ($value === self::SKIP) {
                continue;
            }
            $data[$property->getName()] = $value;
        }
        return $data;
    }

    private const string SKIP = "\0skip";

    /**
     * Scalars, dates, enums, arrays of those and plain value objects. Models and collections are skipped: the
     * snapshot lists teams, players and hits explicitly.
     */
    private function plain(mixed $value): mixed {
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        if ($value instanceof UnitEnum) {
            return $value->name;
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $item = $this->plain($item);
                if ($item !== self::SKIP) {
                    $out[$key] = $item;
                }
            }
            return $out;
        }
        if (is_object($value) && ! $this->isModelOrCollection($value)) {
            return $this->values($value);
        }
        return self::SKIP;
    }

    private function isModelOrCollection(object $value): bool {
        return $value instanceof Model
          || $value instanceof GameInterface
          || $value instanceof PlayerInterface
          || $value instanceof TeamInterface
          || $value instanceof GameModeInterface
          || $value instanceof AbstractCollection
          || $value instanceof Countable;
    }

    /**
     * @param  Game<*, *>  $game
     * @return list<Player<*, *>>
     */
    private function playersByVest(Game $game): array {
        $players = array_values($game->players->getAll());
        usort($players, static fn (Player $a, Player $b) => $a->vest <=> $b->vest);
        return $players;
    }

    /**
     * @param  Game<*, *>  $game
     * @return list<Team<*, *>>
     */
    private function teamsByColor(Game $game): array {
        $teams = array_values($game->teams->getAll());
        usort($teams, static fn (Team $a, Team $b) => $a->color <=> $b->color);
        return $teams;
    }

    /**
     * @param  array<array-key,mixed>  $data
     * @return array<array-key,mixed>
     */
    private function sortKeys(array $data): array {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->sortKeys($value);
            }
        }
        if ( ! array_is_list($data)) {
            ksort($data, SORT_NATURAL);
        }
        return $data;
    }

    /**
     * @param  array<array-key,mixed>  $data
     * @return array<array-key,mixed>
     */
    private function round(array $data): array {
        foreach ($data as $key => $value) {
            if (is_float($value)) {
                $rounded = round($value, self::FLOAT_PRECISION);
                $data[$key] = $rounded === 0.0 ? 0.0 : $rounded; // no "-0.0"
            } elseif (is_array($value)) {
                $data[$key] = $this->round($value);
            }
        }
        return $data;
    }
}
