<?php

declare(strict_types=1);

namespace App\Gate;

use App\Core\Info;
use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameIndex;
use App\Game\Application\Query\GameReader;
use App\Game\Application\Query\GameSort;
use App\Game\Application\Query\StoredGame;
use App\Game\Application\View\GameView;
use App\Game\Application\View\GameViews;
use App\GameModels\Game\Game;
use DateTimeImmutable;
use DateTimeInterface;
use Lsr\Caching\Cache;
use Lsr\LgDomain\Game\System;
use Throwable;

/**
 * The games a gate shows, with the switch to the unified tables on.
 *
 * A game of the tables is stored for a gate or for a console by its code ({@see reference()}), never as an object: a
 * stored object must be readable by every later version. Games are cached until a game is written, so a gate that has
 * nothing new to show asks only which game ended last.
 */
final readonly class GateGames
{
    public function __construct(
        private GameReader $reader,
        private GameIndex  $index,
        private GameViews  $views,
        private Cache      $cache,
    ) {
    }

    /**
     * What `gate-game` and `<system>-game-loaded` hold for a game of the tables.
     *
     * @param DateTimeInterface|null $loaded Set for a game loaded into the console again: when it was loaded
     *
     * @return array{code:string,loaded:int|null}
     */
    public static function reference(string $code, ?DateTimeInterface $loaded = null): array {
        return ['code' => $code, 'loaded' => $loaded?->getTimestamp()];
    }

    /**
     * The game of a stored gate or console state: a reference, or a legacy game object, which the import stores for a
     * game that is in no table yet and which may be left from before the change-over. Anything else names no game.
     *
     * @phpstan-ignore missingType.generics
     */
    public function fromState(mixed $state): Game|GameView|null {
        if (is_array($state)) {
            $code = $state['code'] ?? null;
            if ( ! is_string($code)) {
                return null;
            }
            $game = $this->game($code);
            $loaded = $state['loaded'] ?? null;
            return is_int($loaded) ? $game?->asLoaded(new DateTimeImmutable()->setTimestamp($loaded)) : $game;
        }
        if ( ! $state instanceof Game) {
            return null;
        }
        // Of a result file, or running: its state is only in the object.
        if ($state->id === null || ($state->end === null && $state->start !== null)) {
            return $state;
        }
        // Of the legacy tables: they are not read any more, the same game is found by its code.
        $game = $this->game($state->code);
        return $state->end === null ? $game?->asLoaded($state->fileTime ?? new DateTimeImmutable()) : $game;
    }

    /** A state stored under a key of {@see Info}; one that cannot be read names no game. */
    public function read(string $key, bool $useCache = false): mixed {
        try {
            return Info::get($key, useCache: $useCache);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The finished game that ended last, when it ended after the time.
     *
     * @param list<string> $systems
     */
    public function lastFinished(array $systems, ?int $endedAfter = null): ?GameView {
        $row = $this->index->rows(
            new GameFilter(systems: self::systems($systems), finished: true),
            GameSort::End,
            limit: 1,
        )[0] ?? null;
        if ($row === null || ($endedAfter !== null && $row->end?->getTimestamp() <= $endedAfter)) {
            return null;
        }
        return $this->game($row->code);
    }

    public function game(string $code): ?GameView {
        $stored = $this->stored($code);
        return $stored === null ? null : $this->views->fromStored($stored);
    }

    public function stored(string $code): ?StoredGame {
        return $this->cache->load(
            'gate.game.' . $code,
            fn (): ?StoredGame => $this->reader->byCode($code),
            // Every writer of games cleans the tags of the index, whatever else it cleans
            ['tags' => ['gate', 'games/' . $code, ...GameIndex::CACHE_TAGS], 'expire' => '1 days'],
        );
    }

    /**
     * The systems of a gate as a filter takes them; an unknown one has no games.
     *
     * @param list<string> $systems
     *
     * @return list<System>|null Null for no restriction
     */
    public static function systems(array $systems): ?array {
        if ($systems === []) {
            return null;
        }
        return array_values(array_filter(array_map(System::tryFrom(...), $systems)));
    }
}
