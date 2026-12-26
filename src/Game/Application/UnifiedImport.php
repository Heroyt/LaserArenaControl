<?php

declare(strict_types=1);

namespace App\Game\Application;

use App\Core\Extensions\GameDataExtensionInterface;
use App\Game\Application\Query\GameIndex;
use App\Game\Application\Query\GameReader;
use App\Game\Application\Query\StoredGame;
use App\Game\Infrastructure\DibiLoadSnapshots;
use App\Game\Infrastructure\DibiModeNumbers;
use App\Game\Infrastructure\LegacyModeMappingFile;
use App\GameModels\Game\Lasermaxx\Game as LaserMaxxGame;
use App\GameModels\Game\Player as LegacyPlayer;
use App\GameModels\Game\Team as LegacyTeam;
use App\Models\GameGroup;
use App\Services\GameSaver;
use DateTimeImmutable;
use InvalidArgumentException;
use Lsr\Caching\Cache;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\DibiGameRepository;
use Lsr\LgDomain\Db\DibiGameSnapshots;
use Lsr\LgDomain\Db\Migration\DibiLegacyModeCatalogue;
use Lsr\LgDomain\Exception\InvalidGame;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\Player;
use Lsr\LgDomain\Game\Settings\Evo5Settings;
use Lsr\LgDomain\Game\Settings\Evo6Settings;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Game\Team;
use Lsr\LgDomain\Migration\GameSnapshotRecord;
use Lsr\LgDomain\Migration\Legacy\LegacyGame;
use Lsr\LgDomain\Migration\Legacy\LegacyRow;
use Lsr\LgDomain\Migration\LegacyModeMapping;
use Lsr\LgDomain\Migration\LegacyModeStage;
use Lsr\LgDomain\Migration\MappedGame;
use Lsr\LgDomain\Migration\NoLegacyModeMapping;
use Lsr\LgDomain\Mode\ObservedSettings;
use Lsr\LgDomain\Mode\Setting\StandardSettings;
use Nette\Caching\Cache as NetteCache;
use Psr\Log\LoggerInterface;
use RuntimeException;
use SplObjectStorage;
use Throwable;

/**
 * The import of a result file into the unified tables of lsr/lg-domain, used instead of the legacy save while
 * {@see UnifiedGamesSwitch} is on. {@see DomainImport} builds the game; this finds the stored game it is, keeps what
 * belongs to that one, and writes it with everything a save of a game writes: its legacy mode number, settings
 * snapshot, table, tournament match and LaserLiga outbox row, all in one transaction.
 *
 * A result file written again finds its game by its start. Nothing in the schema refuses a second game with the same
 * start (LAC leaves `games.arena_id` empty), so the import does: one import at a time looks for the stored game and
 * writes.
 */
class UnifiedImport
{
    /** Appended to the name of the database: the names of such locks are the server's */
    private const string LOCK = ':unified-game-import';

    private ?LegacyModeMapping $mapping = null;

    public function __construct(
        private readonly DomainImport       $import,
        private readonly GameReader         $games,
        private readonly DibiGameRepository $repository,
        private readonly DibiModeNumbers    $modeNumbers,
        private readonly DibiGameSnapshots  $snapshots,
        private readonly DibiLoadSnapshots  $loads,
        private readonly Connection         $db,
        private readonly Cache              $cache,
        private readonly LoggerInterface    $logger,
        private readonly string             $mappingFile = '',
        /** Well under the time an import of one file may take, so that it gives up before it has written anything */
        private readonly int                $lockWaitSeconds = 20,
    ) {
    }

    /**
     * @param LaserMaxxGame<*, *> $parsed A finished game somebody played. It gets the code it is stored with, and keeps
     *                                    of its stored game what {@see StaffChoices} keeps.
     *
     * @throws Throwable When nothing of the game was stored
     */
    public function store(LaserMaxxGame $parsed): void {
        // A lock of the database connection: a process that dies while it holds it leaves nothing behind.
        $locked = $this->db->query('SELECT GET_LOCK(CONCAT(DATABASE(), %s), %i)', self::LOCK, $this->lockWaitSeconds)->fetchSingle();
        if ((int) $locked !== 1) {
            throw new RuntimeException('Another import holds the games; this one was not stored.');
        }
        $id = null;
        try {
            $id = GameSaver::whole(fn (): int => $this->write($parsed));
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(CONCAT(DATABASE(), %s))', self::LOCK);
            // A process that read the game while the transaction was open may have cached the old one.
            $parsed->clearCache();
            $tags = [...GameIndex::CACHE_TAGS, 'games/' . $parsed::SYSTEM];
            if ($id !== null) {
                $tags[] = 'games/' . $parsed::SYSTEM . '/' . $id;
            }
            $this->cache->clean([NetteCache::Tags => $tags]);
        }
    }

    /**
     * @param LaserMaxxGame<*, *> $parsed
     *
     * @return int The id of the stored game
     * @throws Throwable
     */
    private function write(LaserMaxxGame $parsed): int {
        $stored = $this->storedGame($parsed);
        if ($stored === null) {
            if (empty($parsed->code)) {
                $parsed->code = uniqid($parsed::getCodePrefix(), false);
            }
            $group = $parsed->group;
            // A result file that asks for a new group parses into one that is not stored yet.
            if ($group instanceof GameGroup && $group->id === null && ! $group->save()) {
                throw new RuntimeException('The new group of the game was not stored.');
            }
        } else {
            $parsed->code = $stored->game->code;
            StaffChoices::keep($parsed, $stored);
        }

        $snapshot = null;
        $game = $this->import->build(
            $parsed,
            // Before the skill: the catalogue mode decides whether a game has team mates, and what the game keeps of the
            // stored one counts, as a recalculation of the stored game counts it.
            function (Game $game) use ($parsed, $stored, &$snapshot): void {
                if ($stored === null) {
                    $snapshot = $this->assignMode($game, $parsed);
                } else {
                    StaffChoices::keepCatalogueMode($game, $stored);
                    $this->continueStored($game, $stored->game);
                }
            },
        );

        $this->repository->save($game);
        $id = $game->id ?? throw new RuntimeException('The stored game has no id.');
        $this->modeNumbers->store([$id => $parsed->mode?->id]);
        if ($snapshot !== null) {
            // The load's own snapshot stays: a second game may be played from it, and its file may be read again.
            $this->snapshots->save($id, $snapshot);
        }
        $this->saveExtensions($parsed);

        return $id;
    }

    /**
     * The game the file is: the one of the system that started when it says, or the game it was read again for.
     *
     * @param LaserMaxxGame<*, *> $parsed
     */
    private function storedGame(LaserMaxxGame $parsed): ?StoredGame {
        $start = DateTimeImmutable::createFromInterface(
            $parsed->start ?? throw new InvalidGame('Only a game with a start can be imported: ' . ($parsed->resultsFile ?? '')),
        );

        // As the legacy save looks for it: an earlier version of the file may give the time the start was pressed.
        return $this->games->byStart(
            System::from($parsed::SYSTEM),
            $start,
            $start->modify('+' . ($parsed->timing->before ?? 20) . ' seconds'),
        ) ?? (empty($parsed->code) ? null : $this->games->byCode($parsed->code));
    }

    /**
     * The catalogue mode and settings snapshot of a game that is not stored yet: of its load when LAC recorded one, else
     * what the migration gives a legacy game (without its rule about games that look solo: a team game stays one until
     * the staff changes it).
     *
     * @param LaserMaxxGame<*, *> $parsed
     */
    private function assignMode(Game $game, LaserMaxxGame $parsed): GameSnapshotRecord {
        $settings = $game->settings;
        $switches = $settings instanceof Evo5Settings || $settings instanceof Evo6Settings ? $settings : null;
        // The columns of the legacy row the library's rule reads.
        $row = new LegacyRow([
            'id_mode'   => $parsed->mode?->id,
            'mode_name' => $game->modeName,
            'zombie_on' => $switches?->zombie->on,
            'switch_on' => $switches?->switch->on,
        ]);
        $mapped = new MappedGame($game, 0, [], [], new LegacyGame($game->system, $row));
        $observed = new ObservedSettings(StandardSettings::schema());
        new LegacyModeStage($this->mapping(), new DibiLegacyModeCatalogue($this->db), $observed)->process($mapped);
        $record = $mapped->snapshot ?? throw new RuntimeException('The game got no settings snapshot.');

        $loadId = DibiLoadSnapshots::loadId($parsed->getMeta());
        $loaded = $loadId === null ? null : $this->loads->find($loadId);
        if ($loaded === null) {
            return $record;
        }
        if ($loaded->modeCode !== '') {
            $game->modeCode = $loaded->modeCode;
        }

        return new GameSnapshotRecord($loaded, false, $loaded->rankable, $loaded->differences($observed->of($game)));
    }

    /**
     * The mapping of the legacy modes (`LAC_MODE_MAPPING`); a file that cannot be read stops no import.
     */
    private function mapping(): LegacyModeMapping {
        if ($this->mapping === null) {
            try {
                $this->mapping = $this->mappingFile === ''
                    ? new NoLegacyModeMapping()
                    : LegacyModeMappingFile::load($this->mappingFile);
            } catch (InvalidArgumentException $e) {
                $this->logger->warning('Games are imported without the mode mapping.', ['exception' => $e]);

                return new NoLegacyModeMapping();
            }
        }

        return $this->mapping;
    }

    /**
     * The game is the stored one written again: it keeps its ids, what no result file holds, and the players, teams and
     * hits the file no longer has, as the legacy tables keep them.
     */
    private function continueStored(Game $game, Game $stored): void {
        $game->assignId($stored->id ?? throw new RuntimeException('The stored game has no id.'));
        $game->visited = $stored->visited;
        $game->photosSecret = $stored->photosSecret;
        $game->photosPublic = $stored->photosPublic;
        $game->arenaId = $stored->arenaId;

        /** @var SplObjectStorage<Team, Team> $teams The team of the game for every stored one */
        $teams = new SplObjectStorage();
        foreach ($stored->teams() as $old) {
            $team = $old->color === null ? null : $game->team($old->color);
            if ($team === null) {
                $team = new Team($old->color, $old->name, $old->score, $old->bonus, $old->position, $old->tournamentTeamId);
                $game->addTeam($team);
            }
            $team->assignId($old->id ?? throw new RuntimeException('The stored team has no id.'));
            $teams[$old] = $team;
        }

        foreach ($stored->players() as $old) {
            $player = $game->player($old->vest);
            if ($player === null) {
                $player = new Player(
                    $old->system,
                    $old->vest,
                    $old->name,
                    $old->score,
                    $old->skill,
                    $old->shots,
                    $old->accuracy,
                    $old->hits,
                    $old->deaths,
                    $old->position,
                    $old->hitsOther,
                    $old->hitsOwn,
                    $old->deathsOther,
                    $old->deathsOwn,
                    $old->userId,
                    $old->tournamentPlayerId,
                    $old->stats,
                );
                $game->addPlayer($player, $old->team === null ? null : $teams[$old->team]);
            }
            $player->assignId($old->id ?? throw new RuntimeException('The stored player has no id.'));
            $player->rosterMemberId = $old->rosterMemberId;
        }
        $this->keepHits($game, $stored);
    }

    /**
     * The legacy save replaces the hits the file has and leaves the others: a player whose pack sent no results has no
     * row of hits in the file, and keeps the stored one.
     */
    private function keepHits(Game $game, Game $stored): void {
        foreach ($stored->players() as $old) {
            $shooter = $game->player($old->vest) ?? throw new RuntimeException('A stored player is missing.');
            $written = [];
            foreach ($shooter->hitsOnPlayers() as $hit) {
                $written[$hit->target->vest] = true;
            }
            foreach ($old->hitsOnPlayers() as $hit) {
                if ( ! isset($written[$hit->target->vest])) {
                    $shooter->addHits(
                        $game->player($hit->target->vest) ?? throw new RuntimeException('A stored player is missing.'),
                        $hit->count,
                    );
                }
            }
        }
    }

    /**
     * What the game data extensions write when a game is saved: the table of the game, its tournament match with the
     * points of the teams and players, the LaserLiga outbox row. The game is last, as its tournament points are
     * calculated from what the teams and players hold.
     *
     * @param LaserMaxxGame<*, *> $parsed
     */
    private function saveExtensions(LaserMaxxGame $parsed): void {
        foreach ($parsed->teams->getAll() as $team) {
            assert($team instanceof LegacyTeam);
            $this->saveData($team, $team::getExtensions());
        }
        foreach ($parsed->players->getAll() as $player) {
            assert($player instanceof LegacyPlayer);
            $this->saveData($player, $player::getExtensions());
        }
        $this->saveData($parsed, $parsed::getExtensions());
    }

    /**
     * @param LaserMaxxGame<*, *>|LegacyTeam<*, *>|LegacyPlayer<*, *> $model
     * @param GameDataExtensionInterface[] $extensions
     */
    private function saveData(LaserMaxxGame|LegacyTeam|LegacyPlayer $model, array $extensions): void {
        foreach ($extensions as $extension) {
            if ( ! $extension->save($model)) {
                throw new RuntimeException('Data of the game were not stored by ' . $extension::class . '.');
            }
        }
    }
}
