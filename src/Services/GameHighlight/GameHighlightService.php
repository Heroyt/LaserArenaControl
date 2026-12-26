<?php

declare(strict_types=1);

namespace App\Services\GameHighlight;

use App\Core\App;
use App\DataObjects\Highlights\GameHighlight;
use App\DataObjects\Highlights\GameHighlightType;
use App\DataObjects\Highlights\HighlightCollection;
use App\DataObjects\Highlights\HighlightDto;
use App\DataObjects\Highlights\HighlightPlayer;
use App\DataObjects\Highlights\TrophyHighlight;
use App\Game\Application\View\GameView;
use App\Game\Application\View\PlayerView;
use App\GameModels\Game\Game;
use App\GameModels\Game\Player;
use App\Services\FeatureConfig;
use App\Services\LaserLiga\LigaApi;
use DateTimeInterface;
use Dibi\DriverException;
use Dibi\Exception;
use GuzzleHttp\Exception\GuzzleException;
use JsonException;
use Lsr\Caching\Cache;
use Lsr\Db\DB;
use RuntimeException;
use Throwable;

class GameHighlightService
{
    public const  string TABLE = 'game_highlights';
    public const string PLAYER_REGEXP = '/@([^@]+)@(?:<([^@]+)>)?/';

    /**
     * @var array<string,array<string,Player|PlayerView|null>>
     * @phpstan-ignore missingType.generics
     */
    private array $playerCache = [];

    /** @var GameHighlightChecker[] */
    private array $gameCheckers = [];
    /** @var PlayerHighlightChecker[] */
    private array $playerCheckers = [];
    /** @var TeamHighlightChecker[] */
    private array $teamCheckers = [];

    /**
     * @param  array<GameHighlightChecker|PlayerHighlightChecker|TeamHighlightChecker>  $checkers
     */
    public function __construct(
        array                          $checkers,
        private readonly Cache         $cache,
        private readonly LigaApi       $api,
        private readonly FeatureConfig $config,
    ) {
        // Distribute checkers
        foreach ($checkers as $checker) {
            if ($checker instanceof GameHighlightChecker) {
                $this->gameCheckers[] = $checker;
            }
            if ($checker instanceof PlayerHighlightChecker) {
                $this->playerCheckers[] = $checker;
            }
            if ($checker instanceof TeamHighlightChecker) {
                $this->teamCheckers[] = $checker;
            }
        }
    }

    /**
     * @param  DateTimeInterface  $date
     * @return HighlightDto[]
     */
    public function getHighlightsDataForDay(DateTimeInterface $date): array {
        $highlights = [];
        $rows = DB::select(self::TABLE, '*')
            ->where('DATE([datetime]) = %d AND [object] IS NOT NULL', $date)
            ->orderBy('rarity')
            ->desc()
            ->cacheTags(
                'highlights',
                'highlights/' . $date->format('Y-m-d'),
                'games/' . $date->format('Y-m-d'),
            )
            ->fetchAll();
        foreach ($rows as $row) {
            try {
                $highlights[] = new HighlightDto(
                    $row->code,
                    $row->datetime,
                    $row->rarity,
                    GameHighlightType::from($row->type),
                    $row->description,
                    isset($row->players) ? json_decode($row->players, true) : null,
                    isset($row->object) ? $this->unserializeHighlight($row->object) : null,
                );
            } catch (Throwable) {

            }
        }
        return $highlights;
    }

    public function getHighlightsForDay(DateTimeInterface $date): HighlightCollection {
        /** @var string[] $rows */
        $rows = DB::select(self::TABLE, '[object]')
            ->where('DATE([datetime]) = %d AND [object] IS NOT NULL', $date)
            ->orderBy('rarity')
            ->desc()
            ->cacheTags(
                'highlights',
                'highlights/' . $date->format('Y-m-d'),
                'games/' . $date->format('Y-m-d'),
            )
            ->fetchPairs();

        $highlights = new HighlightCollection();
        foreach ($rows as $row) {
            $object = $this->unserializeHighlight($row);
            if ($object instanceof GameHighlight) {
                $highlights->add($object);
            }
        }
        return $highlights;
    }

    /**
     * Get all highlight for a game
     *
     * @param  bool  $cache
     *
     * @return HighlightCollection
     * @throws Throwable Cache error
     * @phpstan-ignore missingType.generics
     */
    public function getHighlightsForGame(Game|GameView $game, bool $cache = true): HighlightCollection {
        $dependencies = [
            'tags' => $this->getCacheTags($game),
        ];
        if ( ! $cache) {
            $highlights = $this->loadHighlightsForGame($game);
            // Cache result
            $this->cache->save(
                'game.' . $game->code . '.highlights.' . App::getShortLanguageCode(),
                $highlights,
                $dependencies,
            );
            return $highlights;
        }

        return $this->cache->load(
            'game.' . $game->code . '.highlights.' . App::getShortLanguageCode(),
            fn () => $this->loadHighlightsForGame($game),
            $dependencies,
        );
    }

    /**
     * @return non-empty-string[]
     * @phpstan-ignore missingType.generics
     */
    private function getCacheTags(Game|GameView $game): array {
        return [
            'highlights',
            'highlights/' . $game->start?->format('Y-m-d'),
            'games',
            'games/' . $game::SYSTEM,
            'games/' . $game::SYSTEM . '/' . $game->id,
            'games/' . $game->code,
            'games/' . $game->start?->format('Y-m-d'),
            'games/' . $game->code . '/highlights',
        ];
    }

    /**
     * @param  bool  $generate
     * @return HighlightCollection
     * @throws GuzzleException
     * @phpstan-ignore missingType.generics
     */
    private function loadHighlightsForGame(Game|GameView $game, bool $generate = false): HighlightCollection {
        $ligaActive = $this->config->isFeatureEnabled('LIGA') && $game->sync;
        $highlights = null;
        if ($generate) {
            if ($ligaActive) {
                $highlights = $this->getHighlightsFromLiga($game);
            }
            $highlights ??= $this->generateHighlightsForGame($game);
            $this->saveHighlightCollection($highlights, $game);
            return $highlights;
        }

        $highlights = $this->loadHighlightsForGameFromDb($game);
        if ($ligaActive && $highlights->count() === 0) {
            $highlights = $this->getHighlightsFromLiga($game);
            $this->saveHighlightCollection($highlights, $game);
        }
        if ($highlights->count() === 0) {
            $highlights = $this->generateHighlightsForGame($game);
            $this->saveHighlightCollection($highlights, $game);
        }

        return $highlights;
    }

    /**
     * @return HighlightCollection
     * @throws GuzzleException
     * @throws JsonException
     * @phpstan-ignore missingType.generics
     */
    private function getHighlightsFromLiga(Game|GameView $game): HighlightCollection {
        $response = $this->api->get('/api/games/' . $game->code . '/highlights');
        $response->getBody()->rewind();
        $contents = $response->getBody()->getContents();

        $collection = new HighlightCollection();

        if ($response->getStatusCode() !== 200) {
            // Return empty collection on error
            return $collection;
        }

        /** @var array{type:string,score:int,value:string,description:string}[] $highlights */
        $highlights = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        foreach ($highlights as $highlight) {
            $read = GameHighlightType::from($highlight['type'])->getHighlightClass()::fromJson($highlight, $game);
            if ($read !== null) {
                $collection->add($read);
            }
        }
        return $collection;
    }

    /**
     * @return HighlightCollection
     * @phpstan-ignore missingType.generics
     */
    private function generateHighlightsForGame(Game|GameView $game): HighlightCollection {
        $highlights = new HighlightCollection();

        foreach ($game->teams as $team) {
            foreach ($this->teamCheckers as $checker) {
                $checker->checkTeam($team, $highlights);
            }
        }

        // As on the legacy models, only the first player is checked: their collection has one cursor, which the first
        // player's trophy checks move to its end. A view would check every player, so the same game would say more.
        $players = $game instanceof GameView ? array_slice($game->players->getAll(), 0, 1) : $game->players;
        foreach ($players as $player) {
            foreach ($this->playerCheckers as $checker) {
                $checker->checkPlayer($player, $highlights);
            }
        }

        foreach ($this->gameCheckers as $checker) {
            $checker->checkGame($game, $highlights);
        }

        return $highlights;
    }

    /**
     * @param  HighlightCollection  $collection
     * @return bool
     * @throws DriverException
     * @throws JsonException
     * @phpstan-ignore missingType.generics
     */
    private function saveHighlightCollection(HighlightCollection $collection, Game|GameView $game): bool {
        assert($game->isFinished());
        try {
            DB::getConnection()->begin();
            foreach ($collection->getAll() as $highlight) {
                DB::replace(
                    $this::TABLE,
                    [
                        'code'        => $game->code,
                        'datetime'    => $game->start,
                        'rarity'      => $highlight->rarityScore,
                        'type'        => $highlight->type->value,
                        'description' => $highlight->getDescription(),
                        'players'     => json_encode(
                            $this->getHighlightPlayers($highlight, $game),
                            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                        ),
                        'object' => base64_encode($this->serializeHighlight($highlight)),
                    ],
                );
            }
            DB::getConnection()->commit();
        } catch (Exception) {
            DB::getConnection()->rollback();
            return false;
        }

        $this->cache->clean(
            [
                $this->cache::Tags => [
                    'games/' . $game->code . '/highlights',
                    'highlights/' . $game->start->format('d-m-Y'),
                ],
            ],
        );

        return true;
    }

    /**
     * Get players from highlight
     *
     * @param  GameHighlight  $highlight
     *
     * @return array{name:string,label:string,user:string|null}[]
     * @phpstan-ignore missingType.generics
     */
    public function getHighlightPlayers(GameHighlight $highlight, Game|GameView $game): array {
        preg_match_all($this::PLAYER_REGEXP, $highlight->getDescription(), $matches, PREG_SET_ORDER);
        $players = [];
        foreach ($matches as $match) {
            $name = $match[1];
            $label = $match[2] ?? $name;
            $player = $this->getPlayerByName($name, $game);
            $players[] = ['name' => $name, 'label' => $label, 'user' => $player?->user?->getCode()];
        }
        return $players;
    }

    /**
     * @param  string  $name
     *
     * @phpstan-ignore missingType.generics, missingType.generics
     */
    private function getPlayerByName(string $name, Game|GameView $game): Player|PlayerView|null {
        $this->playerCache[$game->code] ??= [];
        if (array_key_exists($name, $this->playerCache[$game->code])) { // Might be null, which is valid.
            return $this->playerCache[$game->code][$name];
        }
        $this->playerCache[$game->code][$name] = $game instanceof GameView
            ? array_find($game->players->getAll(), static fn (PlayerView $player): bool => $player->name === $name)
            : $game->players->query()->filter('name', $name)->first();
        return $this->playerCache[$game->code][$name];
    }

    /**
     *
     * @return HighlightCollection
     * @phpstan-ignore missingType.generics
     */
    private function loadHighlightsForGameFromDb(Game|GameView $game): HighlightCollection {
        $highlights = new HighlightCollection();
        /** @var string[] $objects */
        $objects = DB::select($this::TABLE, '[object]')
            ->where('[code] = %s && [object] IS NOT NULL', $game->code)
            ->cacheTags(...$this->getCacheTags($game))
            ->fetchPairs();

        foreach ($objects as $object) {
            $highlight = $this->unserializeHighlight($object);
            if ($highlight instanceof TrophyHighlight && ! $highlight->player instanceof HighlightPlayer && $game instanceof GameView) {
                // Stored with a legacy player model, whose hits are in the legacy tables: the same player of this game
                $player = $game->getVestPlayer($highlight->player->vest);
                $highlight = $player === null ? null : new TrophyHighlight($highlight->value, $player, $highlight->rarityScore);
            }
            if ($highlight instanceof GameHighlight) {
                $highlights->add($highlight);
            }
        }

        return $highlights;
    }

    private function serializeHighlight(GameHighlight $highlight): string {
        $serialized = igbinary_serialize($highlight);
        if ($serialized === null) {
            throw new RuntimeException('Failed to serialize game highlight.');
        }
        return $serialized;
    }

    /**
     * @param  string  $highlightDescription
     *
     * @return string
     * @phpstan-ignore missingType.generics
     */
    public function playerNamesToLinks(string $highlightDescription, Game|GameView $game): string {
        $replaced = preg_replace_callback(
            $this::PLAYER_REGEXP,
            function (array $matches) use ($game) {
                $playerName = $matches[1];
                $label = $matches[2] ?? $playerName;

                $player = $this->getPlayerByName($playerName, $game);
                if ( ! isset($player)) {
                    return $label;
                }
                return '<a href="#player-' . str_replace(' ', '_', $playerName) . '" ' .
                    'class="player-link" ' .
                    'data-user="' . $player->user?->getCode() . '" ' .
                    'data-name="' . $playerName . '"  ' .
                    'data-vest="' . $player->vest . '">' . $label . '</a>';
            },
            $highlightDescription,
        );
        return $replaced ?? $highlightDescription;
    }

    private function unserializeHighlight(string $object): mixed {
        $decoded = base64_decode($object, true);
        if ($decoded !== false && $this->canUnserializeHighlight($decoded)) {
            return @igbinary_unserialize($decoded);
        }
        return @igbinary_unserialize($object);
    }

    private function canUnserializeHighlight(string $value): bool {
        $unserialized = @igbinary_unserialize($value);
        return ! (
            ($unserialized === false && $value !== igbinary_serialize(false)) ||
            ($unserialized === null && $value !== igbinary_serialize(null))
        );
    }
}
