<?php

/**
 * Compares the import on the domain with today's import on every finished golden game (LAC-31) and prints every value
 * that differs. It changes no golden file and leaves the database as it was (each game runs in a rolled-back
 * transaction).
 *
 *     LAC_TEST_DB=1 php bin/golden-domain-compare.php [--verbose]
 *
 * Needs the database installed (`bin/console install`). Three comparisons:
 *  - stored:        the rows today's import saves against the rows of the domain game;
 *  - recalculated:  "recalculate scores" on the stored legacy game against the same on the stored domain game;
 *  - golden:        the golden files' recalculation of the parsed file, and their trophies, against the domain.
 */

declare(strict_types=1);

use App\Game\Application\DomainImport;
use App\Game\Application\ParsedGameMapper;
use App\Game\Infrastructure\DibiGameRepository;
use App\Game\Infrastructure\LacRegressionModels;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\Game as AppGame;
use App\GameModels\Game\GameModes\AbstractMode;
use App\GameModels\Game\Lasermaxx\Evo5\Game as Evo5Game;
use App\GameModels\Game\Lasermaxx\Evo6\Game as Evo6Game;
use App\GameModels\Game\Lasermaxx\Evo6\GameModes\SensorTag;
use App\GameModels\Game\Lasermaxx\Game as LaserMaxxGame;
use App\GameModels\Game\Lasermaxx\GameModes\Survival;
use App\GameModels\Game\Lasermaxx\Player as LaserMaxxPlayer;
use App\Tools\ResultParsing\Evo5\ResultsParser as Evo5ResultsParser;
use App\Tools\ResultParsing\Evo6\ResultsParser as Evo6ResultsParser;
use Lsr\Core\App;
use Lsr\Db\Connection;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\Settings\Evo5Settings;
use Lsr\LgDomain\Game\Settings\Evo6Settings;
use Lsr\LgDomain\Migration\Verify\GameFlattener;
use Lsr\LgDomain\Mode\RuleBinding;
use Lsr\LgDomain\Rule\RuleSet;
use Lsr\LgDomain\Rule\StandardRules;
use Lsr\LgDomain\Score\ScoreCalculator;
use Lsr\LgDomain\Skill\NoGuns;
use Lsr\LgDomain\Skill\SkillCalculator;
use Lsr\LgDomain\Trophy\TrophyCalculator;
use Lsr\Orm\ModelRepository;
use Tests\Mocks\NoDbGameGroup;
use Tests\Mocks\NoDbMusicMode;
use Tests\Mocks\NoDbPlayer;
use Tests\Support\Golden\FixedRegressionStatCalculator;
use Tests\Support\Golden\GoldenFixtures;
use Tests\Support\Golden\GoldenGameModes;
use Tests\Support\Golden\GoldenSnapshot;
use Tests\Support\Golden\NullPlayerProvider;

require __DIR__ . '/../tests/bootstrap.php';

if (getenv('LAC_TEST_DB') !== '1') {
    fwrite(STDERR, "Set LAC_TEST_DB=1 and install the database first.\n");
    exit(2);
}
$verbose = in_array('--verbose', $argv, true);

GoldenFixtures::warmUp();
GoldenFixtures::useApplicationContainer();

/** @var array<string,array<string,array{games:array<string,true>,values:int,max:float,examples:list<string>}>> $differences */
$differences = [];
$report = static function (string $phase, string $field, string $fixture, mixed $legacy, mixed $domain) use (&$differences): void {
    if (same($legacy, $domain)) {
        return;
    }
    $entry = &$differences[$phase][$field];
    $entry ??= ['games' => [], 'values' => 0, 'max' => 0.0, 'examples' => []];
    $entry['games'][$fixture] = true;
    $entry['values']++;
    if (is_numeric($legacy) && is_numeric($domain)) {
        $entry['max'] = max($entry['max'], abs((float) $domain - (float) $legacy));
    }
    if (count($entry['examples']) < 3) {
        $entry['examples'][] = sprintf('%s: %s -> %s', substr($fixture, 0, 24), show($legacy), show($domain));
    }
};

function same(mixed $a, mixed $b): bool {
    if ($a === null || $b === null) {
        return $a === $b;
    }
    if (is_numeric($a) && is_numeric($b)) {
        return abs((float) $a - (float) $b) < 0.0001;
    }
    return (string) $a === (string) $b;
}

function show(mixed $value): string {
    return $value === null ? 'null' : (is_numeric($value) ? (string) $value : (is_bool($value) ? var_export($value, true) : 'text'));
}

/**
 * The golden harness' parse with the application's own classes, so the game can be saved as today's import saves it.
 */
function importable(string $system, string $fixture, string $contents, FixedRegressionStatCalculator $calculator): AppGame {
    $players = new NullPlayerProvider();
    $modes = new GoldenGameModes();
    $parser = $system === 'evo6'
        ? new class ($players, $modes, Evo6Game::class) extends Evo6ResultsParser {
            public const string MUSIC_CLASS = NoDbMusicMode::class;
            public const string GAME_GROUP_CLASS = NoDbGameGroup::class;
            public const string USER_CLASS = NoDbPlayer::class;
        }
        : new class ($players, $modes, Evo5Game::class) extends Evo5ResultsParser {
            public const string MUSIC_CLASS = NoDbMusicMode::class;
            public const string GAME_GROUP_CLASS = NoDbGameGroup::class;
            public const string USER_CLASS = NoDbPlayer::class;
        };
    $parser->setSource($fixture, $contents, GoldenSnapshot::FILE_MTIME);
    $game = $parser->parse();
    assert($game instanceof AppGame && $game instanceof LaserMaxxGame);
    $game->code = $game::getCodePrefix() . substr(md5($fixture), 0, 13);
    $property = new ReflectionProperty(LaserMaxxPlayer::class, 'calculator');
    foreach ($game->players->getAll() as $player) {
        $property->setValue($player, $calculator);
    }
    return $game;
}

/** @return list<array<string,mixed>> */
function rows(Connection $db, string $sql, mixed ...$args): array {
    $rows = [];
    foreach ($db->query($sql, ...$args)->fetchAll() as $row) {
        $values = [];
        foreach ($row->toArray() as $column => $value) {
            $values[(string) $column] = $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value;
        }
        $rows[] = $values;
    }
    return $rows;
}

/** The score bonus rules of the legacy mode class, as lsr/lg-domain's docs/rules.md maps them. */
function rules(?AbstractMode $mode): RuleSet {
    $bindings = match (true) {
        $mode instanceof Survival => [new RuleBinding('survivor-bonus', ['points' => 1000, 'requireAmmo' => true, 'resetAmmoRest' => true])],
        $mode instanceof SensorTag => [new RuleBinding('survivor-bonus', ['points' => 1000, 'requireAmmo' => false])],
        default => [],
    };
    return RuleSet::fromBindings(StandardRules::registry(), $bindings);
}

/** @param array<string,mixed> $legacy @param array<string,mixed> $domain */
function compareColumns(Closure $report, string $kind, string $fixture, array $legacy, array $domain, array $rename, array $skip): void {
    foreach ($legacy as $column => $value) {
        if (in_array($column, $skip, true)) {
            continue;
        }
        $target = $rename[$column] ?? $column;
        if ( ! array_key_exists($target, $domain)) {
            $report('stored', $kind . '.' . $column . ' (no unified column)', $fixture, $value, null);
            continue;
        }
        $report('stored', $kind . '.' . $column, $fixture, $value, $domain[$target]);
    }
}

$db = App::getServiceByType(Connection::class);
assert($db instanceof Connection);
$repository = new DibiGameRepository($db);
$calculator = new FixedRegressionStatCalculator();
$import = new DomainImport(new ParsedGameMapper(), $calculator, new NoGuns());
$snapshot = new GoldenSnapshot(GoldenFixtures::serializer());
$calculatorProperty = new ReflectionProperty(LaserMaxxPlayer::class, 'calculator');
$compared = 0;
$skipped = 0;
$players = 0;
/** @var array<string,true> $wrongTeamSize Games whose TEAM lines give another player count than their PACK lines */
$wrongTeamSize = [];

foreach (GoldenFixtures::games() as $path) {
    $fixture = basename($path);
    $golden = json_decode((string) file_get_contents(GoldenFixtures::goldenPath($path)), true, 512, JSON_THROW_ON_ERROR);
    if (isset($golden['error']) || ! ($golden['finished'] ?? false)) {
        $skipped++;
        continue;
    }
    $contents = (string) file_get_contents($path);
    $system = $golden['system'];

    ModelRepository::clearInstances();
    $db->begin();
    try {
        $legacy = importable($system, $fixture, $contents, $calculator);
        $mode = $legacy->mode;
        if ($mode !== null) {
            $db->insertIgnore('game_modes', ['id_mode' => $mode->id, 'name' => $mode->name, 'type' => $mode->type->value]);
        }

        // The parts of the skill as today's import computes them: before anything is saved.
        $atImport = $snapshot->parse($system, $fixture, $contents);
        $legacyParts = [];
        foreach ($atImport->players->getAll() as $player) {
            $legacyParts[$player->vest] = $player->getSkillParts();
        }

        foreach ($atImport->teams->getAll() as $team) {
            $members = count(array_filter($atImport->players->getAll(), static fn ($p): bool => $p->team === $team));
            if ($members !== $team->playerCount) {
                $wrongTeamSize[$fixture] = true;
            }
        }
        if ( ! $legacy->save()) {
            throw new RuntimeException('The legacy save failed.');
        }
        $game = $import->build($snapshot->parse($system, $fixture, $contents));
        $skill = new SkillCalculator(new LacRegressionModels($calculator, $mode instanceof AbstractMode ? $mode : null), new NoGuns());
        foreach ($game->players() as $player) {
            $parts = $skill->parts($player);
            foreach ($legacyParts[$player->vest] as $part => $value) {
                $report('skill part at import', $part, $fixture, round($value, 3), round($parts->{$part}, 3));
            }
        }
        $repository->save($game);
        $compared++;
        $players += $game->playerCount();

        // Stored rows.
        $gameRow = rows($db, 'SELECT * FROM %n WHERE [code] = %s', $system . '_games', $legacy->code)[0];
        $unified = rows($db, 'SELECT * FROM [games] WHERE [id] = %i', $game->id)[0];
        $settings = rows($db, 'SELECT * FROM %n WHERE [game_id] = %i', 'game_settings_' . $system, $game->id)[0] ?? [];
        // The legacy column holds the meta serialized with igbinary and base64, the unified one JSON.
        if (is_string($gameRow['meta'] ?? null)) {
            $gameRow['meta'] = GameFlattener::meta((array) igbinary_unserialize((string) base64_decode($gameRow['meta'], true)));
        }
        if (is_string($unified['meta'] ?? null)) {
            $unified['meta'] = GameFlattener::meta((array) json_decode($unified['meta'], true, 512, JSON_THROW_ON_ERROR));
        }
        compareColumns($report, 'game', $fixture, $gameRow, $unified + $settings, ['id_music' => 'music_id', 'id_group' => 'group_id'], ['id_game', 'id_mode', 'id_table', 'sync']);

        $legacyTeams = [];
        foreach (rows($db, 'SELECT * FROM %n WHERE [id_game] = %i ORDER BY [id_team]', $system . '_teams', $gameRow['id_game']) as $row) {
            $legacyTeams[$row['id_team']] = $row;
        }
        $teams = [];
        $teamColors = [];
        foreach (rows($db, 'SELECT * FROM [game_teams] WHERE [game_id] = %i', $game->id) as $row) {
            $teams[$row['color']] = $row;
            $teamColors[$row['id']] = $row['color'];
        }
        $report('stored', 'team count', $fixture, count($legacyTeams), count($teams));
        foreach ($legacyTeams as $row) {
            compareColumns($report, 'team', $fixture, $row, $teams[$row['color']] ?? [], ['id_tournament_team' => 'tournament_team_id'], ['id_team', 'id_game']);
        }

        $domainPlayers = [];
        foreach (rows($db, 'SELECT * FROM [game_players] [p] LEFT JOIN %n [s] ON [s.player_id] = [p.id] WHERE [p.game_id] = %i', 'game_player_stats_' . $system, $game->id) as $row) {
            $domainPlayers[$row['vest']] = $row;
        }
        $legacyPlayers = [];
        foreach (rows($db, 'SELECT * FROM %n WHERE [id_game] = %i', $system . '_players', $gameRow['id_game']) as $row) {
            $legacyPlayers[$row['id_player']] = $row;
        }
        $report('stored', 'player count', $fixture, count($legacyPlayers), count($domainPlayers));
        foreach ($legacyPlayers as $row) {
            $domain = $domainPlayers[$row['vest']] ?? [];
            compareColumns($report, 'player', $fixture, $row, $domain, ['id_user' => 'user_id', 'id_tournament_player' => 'tournament_player_id'], ['id_player', 'id_game', 'id_team']);
            $report(
                'stored',
                'player.team',
                $fixture,
                $row['id_team'] === null ? null : $legacyTeams[$row['id_team']]['color'],
                ($domain['team_id'] ?? null) === null ? null : $teamColors[$domain['team_id']],
            );
        }

        $legacyHits = [];
        foreach (rows($db, 'SELECT [h.*] FROM %n [h] JOIN %n [p] ON [p.id_player] = [h.id_player] WHERE [p.id_game] = %i', $system . '_hits', $system . '_players', $gameRow['id_game']) as $row) {
            $legacyHits[$legacyPlayers[$row['id_player']]['vest'] . '>' . $legacyPlayers[$row['id_target']]['vest']] = $row['count'];
        }
        $domainHits = [];
        foreach (rows($db, 'SELECT [p.vest] AS [shooter], [t.vest] AS [target], [h.count] FROM [game_hits] [h] JOIN [game_players] [p] ON [p.id] = [h.player_id] JOIN [game_players] [t] ON [t.id] = [h.target_id] WHERE [p.game_id] = %i', $game->id) as $row) {
            $domainHits[$row['shooter'] . '>' . $row['target']] = $row['count'];
        }
        foreach (array_keys($legacyHits + $domainHits) as $pair) {
            $report('stored', 'hits', $fixture, $legacyHits[$pair] ?? null, $domainHits[$pair] ?? null);
        }

        // Trophies, against the golden file.
        $stored = $repository->find((int) $game->id);
        assert($stored instanceof Game);
        $trophies = new TrophyCalculator();
        foreach ($golden['trophies']['players'] as $expected) {
            $player = $stored->player($expected['vest']);
            $report('golden', 'trophy.main', $fixture, $expected['main'], $player === null ? null : $trophies->main($player)->value);
            $all = $player === null ? [] : array_map(static fn ($trophy): string => $trophy->value, $trophies->obtained($player));
            $want = $expected['all'];
            sort($all);
            sort($want);
            $report('golden', 'trophy.all', $fixture, implode(',', $want), implode(',', $all));
        }
        $bests = $trophies->bests($stored);
        foreach ($golden['trophies']['bests'] as $category => $vest) {
            $best = $bests[$category] ?? null;
            $report('golden', 'trophy.best.' . $category, $fixture, $vest, $best?->vest);
        }

        // Recalculation: today's on the stored legacy game, the domain's on the stored domain game.
        ModelRepository::clearInstances();
        $loaded = GameFactory::getByCode((string) $legacy->code);
        assert($loaded !== null);
        foreach ($loaded->players->getAll() as $player) {
            $calculatorProperty->setValue($player, $calculator);
        }
        $loaded->mode = $mode;
        $loaded->recalculateScores();
        $loaded->calculateSkills();
        (new ScoreCalculator())->recalculate($stored, rules($mode instanceof AbstractMode ? $mode : null));
        $skill->apply($stored);

        $goldenPlayers = array_column($golden['recalculated']['players'], null, 'vest');
        foreach ($loaded->players->getAll() as $player) {
            $domain = $stored->player((int) $player->vest);
            assert($domain !== null);
            foreach (['score', 'position', 'skill'] as $field) {
                $report('recalculated', 'player.' . $field, $fixture, $player->{$field}, $domain->{$field});
                $report('golden', 'recalculated.player.' . $field, $fixture, $goldenPlayers[$player->vest][$field] ?? null, $domain->{$field});
            }
        }
        // A stored legacy game holds hitOwn as deathOwn (lsr/lg-result-parsing before its fix): the part of a score
        // difference that this explains, per player of a team game.
        $settings = $stored->settings;
        $deathOwnError = $stored->type->isTeam() && ($settings instanceof Evo5Settings || $settings instanceof Evo6Settings)
            ? (int) $settings->scoring->deathOwn - (int) $settings->scoring->hitOwn
            : 0;
        foreach ($loaded->players->getAll() as $player) {
            $domain = $stored->player((int) $player->vest);
            assert($domain !== null);
            $report('recalculated', 'score difference left after scoring_death_own', $fixture, 0, $domain->score - $player->score - $domain->deathsOwn * $deathOwnError);
        }
        $goldenTeams = array_column($golden['recalculated']['teams'] ?? [], null, 'color');
        foreach ($loaded->teams->getAll() as $team) {
            $domain = $stored->team($team->color);
            foreach (['score', 'position'] as $field) {
                $report('recalculated', 'team.' . $field, $fixture, $team->{$field}, $domain?->{$field});
                $report('golden', 'recalculated.team.' . $field, $fixture, $goldenTeams[$team->color][$field] ?? null, $domain?->{$field});
            }
        }
    } finally {
        $db->rollback();
    }
}

printf("Compared %d finished golden games (%d players), skipped %d unfinished or unparsable.\n", $compared, $players, $skipped);
printf("Games whose TEAM lines give a wrong player count: %d.\n", count($wrongTeamSize));
foreach ($differences as $phase => $fields) {
    echo "\n== {$phase}\n";
    ksort($fields);
    foreach ($fields as $field => $entry) {
        printf(
            "%-48s games %3d (wrong team size %2d, recalculated score differs %2d)  values %4d  max %s\n",
            $field,
            count($entry['games']),
            count(array_intersect_key($entry['games'], $wrongTeamSize)),
            count(array_intersect_key($entry['games'], $differences['recalculated']['player.score']['games'] ?? [])),
            $entry['values'],
            $entry['max'],
        );
        if ($verbose) {
            foreach ($entry['examples'] as $example) {
                echo "      {$example}\n";
            }
        }
    }
}
exit($differences === [] ? 0 : 1);
