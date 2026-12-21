# Golden-file tests: results, scores, skill, trophies and the LaserLiga payload

A regression oracle for everything a player or a LaserLiga user can see about a game. Each fixture is a real
LaserMaxx `.game` result file (sanitised, see below) in `games/`, with the expected output next to it:

```
games/evo5-0504011-0053_archive-3-team-zakladny.game          the result file, personal data replaced
games/evo5-0504011-0053_archive-3-team-zakladny.golden.json   what the code makes of it today
```

`tests/Unit/GoldenFileTest.php` (part of `composer test`, about 0.3 s for all fixtures) re-parses every fixture and
compares the result with its golden file. Any change of a score, ranking, skill value, trophy or of the payload sent
to LaserLiga shows up as a failing test with a diff, and as a diff of the `*.golden.json` files in the pull request.

## What a golden file contains

| Section | Content |
|---|---|
| `console`, `system` | `SITE{id,version,EVO-x}` of the file, parser that handled it (`evo5` / `evo6`) |
| `parsed` | The game exactly as the parser returns it: mode (name, type, class), timing, scoring rules, settings, `meta` (decoded `GROUP` metadata), every team and every player (stats, score, position, hits matrix row `hitPlayers`: target vest => hits) |
| `finished` | `Game::isFinished()`. `LigaApi::syncGames()` drops unfinished games, so they get no more sections |
| `trophies` | Per player the main trophy and all trophies (`PlayerTrophy`), and the best player of every classic "best" category |
| `recalculated` | A second parse after `Game::recalculateScores()` + `calculateSkills()`: team and player score and position, skill and its parts (hits, K:D, accuracy, position, team hits, bonuses) |
| `ligaPayload` | The request body of `LigaApi::syncGames()` for the game as the import leaves it (skills calculated, file scores kept) |
| `error` | Instead of everything above, when the parser rejects the file: exception class and first line of the message |
| `warnings` | PHP warnings/notices raised while computing the above (a warning is behaviour too). Deprecations are not recorded: they depend on the PHP version |

Keys are sorted, floats are rounded to 4 decimals, so the files are stable and reviewable.

### How the LaserLiga payload is produced

`LigaApi::syncGames()` builds the body with `$serializer->serialize(['system' => ..., 'games' => $games], 'json')`
and sends it. The snapshot makes exactly that call with the application's own `symfony.serializer` service (from the
DI container, with the production normalizers and JSON options), without refactoring `LigaApi`. What is not run is
everything around it: the HTTP calls, the lookup of linked users and the `LigaApiExtension`s, none of which is part
of the payload of a game from a result file. Unfinished games get no payload, as in the app.

## Commands

PHP 8.4 is needed (the lock rejects 8.5+), e.g. `/opt/homebrew/opt/php@8.4/bin/php $(which composer) <script>`.

```sh
composer test                              # includes the golden tests
vendor/bin/phpunit tests/Unit/GoldenFileTest.php
composer golden:update                     # rewrite every *.golden.json from the current code
composer golden:add -- path/to/0123.game   # sanitise a result file, add it as a fixture, generate its golden file
```

**A regenerated diff must be reviewed.** `composer golden:update` makes the tests pass again by accepting whatever
the code does now. A diff of a `*.golden.json` file is a change of what players or LaserLiga see: read every changed
line in the pull request and explain it (intended rework) or fix the code. Never commit a regenerated file that
nobody has read.

### Adding result files (e.g. new EVO-6 probes)

`composer golden:add -- <file.game | directory> ...` is the only intended way: it removes personal data, names the
fixture `<system>-<console version>-<source name>-<profile title>.game`, writes it to `games/` and generates the golden
file. Then review the new `*.golden.json` (does the game look right? are the warnings expected?) and commit both
files. Never copy a raw result file into `games/`: `GameFileSanitiserTest` fails for any real name.

## Sanitising (no personal data in the repository)

`tests/Support/Golden/GameFileSanitiser.php` (used by `bin/golden-sanitise.php`) replaces, deterministically and
leaving every other byte of the file untouched:

* `PACK` player names with `Player 01`, `Player 02`, ... in file order. The same original name always gets the same
  fake name within a file;
* custom team names in `TEAM`/`TEAMS` with `Fake team N` (the console's colour names such as `Blue team` stay);
* free-text titles in `GAME`/`GROUP` with `Fake group` (the console's `<date> - N players` titles stay);
* in the `GROUP` metadata blob written by LAC (`base64(deflate(deflate(json)))`): `pNn` names (the same fake name as
  the vest in `PACK`), `pNu` LaserLiga user codes (`1-FK001`, ...) and `tNn` team names. The integrity `hash` of the
  metadata is recomputed from the fake names when it was valid in the original, so the parser trusts the metadata
  exactly as it did before (otherwise the metadata would silently be ignored);
* the MyLaserMaxx result link of EVO-6 `PACKX` (`https://my.lasermaxx.com/fake001`).

Verified on all 379 parsable candidate files: the sanitised file gives the same parsed game (apart from the names),
recalculated scores, skills, trophies and payload, and the same metadata validity as the original.

`GameFileSanitiserTest` enforces it on every fixture: every personal field must match the pattern of the fake values
(`findPersonalData()`, written independently of the replacement code) and sanitising a fixture must change nothing.
It deliberately does not carry a list of real names: such a list would itself be personal data.

Not replaced, because they are not about a person: the profile title/description, mine/pod names, music paths,
the site id and console version.

## What is pinned (not taken from the file)

The harness has no database, network or clock. The values the application takes from them are pinned, so that the
golden files do not depend on an arena's data:

| Pinned | How |
|---|---|
| Game mode rows (`game_modes`, `game_modes-names`) | `GoldenGameModes`: the profile title is matched against a small catalogue (CSGO, Apokalypsa, Základny, Barvičky, TMA, Survival); anything else is a plain (team) deathmatch. The mode *class* is resolved by the real `GameModeFactory`. Database-only attributes of a mode (id, systems, variations list) are fixed values |
| Regression models for skill (fitted to an arena's history in production) | `FixedRegressionStatCalculator`: constant coefficient lists. The formulas that turn a model into skill are real |
| Entity ids, game code | Sequential ids (`1`, `2`, ...) and a code derived from the fixture name |
| File modification time (`fileTime`) | `GoldenSnapshot::FILE_MTIME` |
| Linked LaserLiga users | nobody is linked |
| Hits of players without a `HITS` row | `Model\Evo5\Player` / `Model\Evo6\Player::loadHits()` does not ask the database (it would find nothing) |
| Players of each team | Added to `Team::$players` as a game loaded from the database has them (needed by `recalculateScores()`) |

## Choice of the fixtures

The first 40 files come from ~420 local candidates, chosen so that everything listed in the task is covered at least once
(the 42 arena samples added later are described under [Arena samples](#arena-samples)):

* **every console version present**: EVO-5 0503001, 0503008, 0504006, 0504009, 0504010, 0504011, 0504013, 0504014 and
  EVO-6 0602016, 0602018, 0602022;
* **both systems**: 33 EVO-5 and 7 EVO-6 files (46 and 36 with the arena samples);
* **team and solo** games, and the game modes found: team deathmatch (with 2 to 6 teams), solo deathmatch,
  CSGO, Apokalypsa, Základny, TMA, Barvičky, Survival;
* **short and stopped games** (23 s to 6 min of a 10 or 15 min game), unfinished games (loaded but not played, no results);
* **edge cases**: games with 0 hits, the largest EVO-5 games (11 players) and the largest EVO-6 game (14 players), the
  smallest ones (2 players), a game without teams, VIP games, games with bonuses and pod hits, the oldest console;
* **recalculation**: 12 files whose scores change when recalculated from hits/deaths/shots;
* **decoded `GROUP` metadata** with player names, user codes and team names (the sanitiser is exercised on it);
* **parse errors** (`error` section): one file each for "Cannot find Team", "Cannot find Player", wrong system header,
  wrong argument count in `PACKX`, in `HITS`, and an empty file;
* the corrupted EVO-6 file of `results-test` (`0021_archive`, see `Docs/lasermaxx/parts/game-and-results.md`).

Several files record real parser/model behaviour that is probably a bug and is therefore *intentionally pinned*:
`recalculateScores()` on EVO-6 games reads bonus counts of a `null` player bonus (the `null property read` warnings),
old metadata that cannot be inflated (`gzinflate(): data error`), `PACK` records with 4 arguments
(`Undefined array key 4`). Fixing them will change the golden files, which is the point.

### Fixtures

Sources are paths in `Apps/LaserArenaControl` (git-ignored arena data; `results-test/` is tracked). "Players/teams"
are the parsed counts.

| Fixture | Source | Console | Mode | Players/teams | Covers |
|---|---|---|---|---|---|
| `evo5-0503001-0588_archive-t-ochranci-zvirat.game` | `lmx/results/0588_archive.game` | 0503001 | Team deathmatch (team) | 8/2 | bonuses; pod hits; recalculation changes scores; warnings: Undefined array key 4, gzinflate(): data error |
| `evo5-0503008-0607_archive-zz-test.game` | `lmx/results/0607_archive.game` | 0503008 | Team deathmatch (team) | 11/6 | short game (99 s of 180 s); bonuses; pod hits |
| `evo5-0504006-0615_archive-2-solo-dubstep.game` | `lmx/results/0615_archive.game` | 0504006 | Deathmatch (solo) | 2/1 | warnings: gzinflate(): data error |
| `evo5-0504006-0616_archive-3-team-tma.game` | `lmx/results/0616_archive.game` | 0504006 | TMA (team) | 5/2 | warnings: gzinflate(): data error |
| `evo5-0504006-0619_archive-3-team-apokalypsa.game` | `lmx/results/0619_archive.game` | 0504006 | Apokalypsa (team) | 6/1 | short game (83 s of 900 s); warnings: gzinflate(): data error |
| `evo5-0504006-0632-3-team-payload.game` | `lmx/results/0632.game` | 0504006 | Team deathmatch (team) | 9/3 | unfinished (not synced); warnings: gzinflate(): data error |
| `evo5-0504009-0063_archive-1-team-narozeniny.game` | `lmx/results/0063_archive.game` | 0504009 | Team deathmatch (team) | 10/5 | bonuses; pod hits; warnings: gzinflate(): data error |
| `evo5-0504010-0030_archive-1-team-deathmach.game` | `lmx/results/0030_archive.game` | 0504010 | Team deathmatch (team) | 11/2 |  |
| `evo5-0504010-0063_error-3-team-ttt.game` | `lmx/results/0063_error.game` | 0504010 | - | - | error: Cannot find Team - "0" |
| `evo5-0504010-0086_archive-3-team-csgo.game` | `lmx/results/0086_archive.game` | 0504010 | CSGO (team) | 6/2 | short game (96 s of 1500 s) |
| `evo5-0504010-0183_error-3-team-ttt.game` | `lmx/results/0183_error.game` | 0504010 | - | - | error: Cannot find Player - "7" |
| `evo5-0504011-0019_archive-tucnaci-valky.game` | `lmx/results/0019_archive.game` | 0504011 | Team deathmatch (team) | 10/2 | short game (267 s of 600 s); VIP |
| `evo5-0504011-0020_archive-1-team-default.game` | `lmx/results/0020_archive.game` | 0504011 | Team deathmatch (team) | 9/2 | short game (23 s of 900 s); VIP |
| `evo5-0504011-0026_archive-3-team-csgo.game` | `lmx/results/0026_archive.game` | 0504011 | CSGO (team) | 7/3 | short game (138 s of 600 s); VIP; recalculation changes scores |
| `evo5-0504011-0031_archive-1-team-deathmachbm.game` | `lmx/results/0031_archive.game` | 0504011 | Team deathmatch (team) | 11/2 | bonuses |
| `evo5-0504011-0035_archive-3-team-apokalypsa.game` | `lmx/results/0035_archive.game` | 0504011 | Apokalypsa (team) | 10/1 | short game (110 s of 900 s) |
| `evo5-0504011-0053_archive-3-team-zakladny.game` | `lmx/results/0053_archive.game` | 0504011 | Základny (team) | 7/2 | bonuses; recalculation changes scores |
| `evo5-0504011-0075_archive-2-solo-deathmach.game` | `lmx/results/0075_archive.game` | 0504011 | Deathmatch (solo) | 9/1 |  |
| `evo5-0504011-0094_error-1-team-deathmach13bm.game` | `lmx/results/0094_error.game` | 0504011 | - | - | error: Invalid results system type. - SITE: ["53874","050 |
| `evo5-0504011-0721_archive-2-solo-deathmach.game` | `lmx/results/0721_archive.game` | 0504011 | Deathmatch (solo) | 9/1 | short game (25 s of 900 s); bonuses |
| `evo5-0504011-0746_archive-3-team-real-life.game` | `lmx/results/0746_archive.game` | 0504011 | Team deathmatch (team) | 8/2 | short game (370 s of 600 s); 0 hits; VIP |
| `evo5-0504011-0753-3-team-barvicky.game` | `lmx/results/0753.game` | 0504011 | Barvičky (team) | 5/5 | unfinished (not synced) |
| `evo5-0504011-1738_error-3-team-chra-vip.game` | `lmx/results/1738_error.game` | 0504011 | - | - | error: Invalid argument count in PACKX |
| `evo5-0504011-1741_error-3-team-chra-vip.game` | `lmx/results/1741_error.game` | 0504011 | - | - | error: Invalid argument count in HITS |
| `evo5-0504013-0571-0-team-default.game` | `lmx/results/0571.game` | 0504013 | Team deathmatch (team) | 2/0 | short game (61 s of 900 s); 0 hits |
| `evo5-0504013-0953_archive-3-team-tma.game` | `lmx/results/0953_archive.game` | 0504013 | TMA (team) | 11/3 | bonuses |
| `evo5-0504013-0954_archive-3-solo-survival.game` | `lmx/results/0954_archive.game` | 0504013 | Survival (solo) | 11/1 | short game (829 s of 1800 s); bonuses; pod hits; recalculation changes scores |
| `evo5-0504013-0957_archive-3-team-zakladny.game` | `lmx/results/0957_archive.game` | 0504013 | Základny (team) | 8/2 | bonuses; recalculation changes scores |
| `evo5-0504014-0022_archive-3-solo-survivalbm.game` | `results-test/0022_archive.game` | 0504014 | Survival (solo) | 9/1 | bonuses; GROUP metadata; recalculation changes scores |
| `evo5-0504014-0025_archive-3-team-zakladny-mz.game` | `results-test/0025_archive.game` | 0504014 | Základny (team) | 6/2 | bonuses; GROUP metadata; recalculation changes scores |
| `evo5-0504014-0836_archive-9-t-dmbm.game` | `lmx/results/0836_archive.game` | 0504014 | Team deathmatch (team) | 10/2 | GROUP metadata |
| `evo5-0504014-0856_archive-9-s-dm7.game` | `lmx/results/0856_archive.game` | 0504014 | Deathmatch (solo) | 7/1 | short game (67 s of 900 s) |
| `evo5-unknown-0185_error.game` | `lmx/results/0185_error.game` | - | - | - | error: The results file cannot be parsed: evo5-unknown-01 |
| `evo6-0602016-0003-1-solo-action.game` | `lmx/results/evo6/0003.game` | 0602016 | Deathmatch (solo) | 9/1 | recalculation changes scores; warnings: gzinflate(): data error, null property read |
| `evo6-0602016-0021_archive-1-solo-action.game` | `results-test/0021_archive.game` | 0602016 | Deathmatch (solo) | 9/1 | recalculation changes scores; warnings: gzinflate(): data error, null property read |
| `evo6-0602018-0251-1-solo-action.game` | `lmx/results/evo6/0251.game` | 0602018 | Deathmatch (solo) | 6/1 | pod hits; recalculation changes scores; warnings: gzinflate(): data error, null property read |
| `evo6-0602022-0009-new-team-play.game` | `lmx/results/evo6/0009.game` | 0602022 | Team deathmatch (team) | 4/3 | short game (326 s of 900 s); warnings: null property read |
| `evo6-0602022-0010-new-team-play.game` | `lmx/results/evo6/0010.game` | 0602022 | Team deathmatch (team) | 2/1 | short game (349 s of 900 s); 0 hits; recalculation changes scores; warnings: null property read |
| `evo6-0602022-0064-06-csgo.game` | `lmx/resultsTest/0064.game` | 0602022 | CSGO (team) | 8/2 | short game (203 s of 900 s); GROUP metadata; warnings: null property read |
| `evo6-0602022-zakladny-05-zakladny-mz.game` | `lmx/zakladny.game` | 0602022 | Základny (team) | 14/2 | short game (70 s of 600 s); GROUP metadata; recalculation changes scores; warnings: null property read |

### Arena samples

42 files taken read-only from the result folders the LAC containers mount at three arenas (`fsTs` FUNSPACE and `lapTs`
Písek: `/var/www/lmx6/results`, EVO-6, 999 files each, Oct to Dec 2026; `pardubice`: `/var/www/lmx/results`, EVO-5, 286
files, Dec 2026), then sanitised with `composer golden:add` like every other fixture. The fixture name carries the
arena (`fs`, `pisek`, `pardubice`) and the file number. Every file of an arena has the same console version (EVO-6
0602022 at both EVO-6 arenas, EVO-5 0504013 at Pardubice), so the samples vary in mode, size and length instead.

Chosen per arena (not at random, near-duplicates left out; about 90 % of the files are the plain team or solo
deathmatch profiles, each of which is represented):

* **profiles**: the common deathmatch profiles in the game lengths in use (10, 13 and 15 min), team and solo, plus
  every rarer one at least once (CSGO, Základny, Apokalypsa, Barvičky, TMA, Survival, Gladiator, Revolver, KNP, the
  `H3S` variant); at Pardubice the `1-DM`, `2-DM`, `3-TMA`, `3-S-TMA` profiles, a 10 and a 20 min game and a profile with a
  free-text title (`1-DM` games have 2 to 6 teams);
* **size**: the largest games (15 players at FUNSPACE, 18 at Písek, 14 at Pardubice) and the smallest (2 players);
  1, 2 up to 6 teams;
* **length**: games stopped early (4 s to 665 s of a 600 to 900 s game) and unfinished games (loaded, not played);
* **metadata**: `GROUP` metadata of LAC (player and team names, a LaserLiga game group id and name), games without it;
* **recalculation**: 9 games whose scores change when recalculated (Základny, TMA, `H3S` and Survival games, mostly
  with bonuses), the others recalculate to the file values.

No arena file broke the parser or the sanitiser: all 2284 files of the three folders were run through the sanitiser and
the golden snapshot, none has a parse error and none has personal data left after sanitising. The EVO-6 samples
carry the same intentionally pinned `null property read` warnings as the earlier EVO-6 fixtures. The fixtures were
also compared with every player and custom team name of all three arenas: nothing but the fake values and the
console's default colour names remains.

| Fixture | Source (arena, folder, file) | Console | Mode | Players/teams | Covers |
|---|---|---|---|---|---|
| `evo5-0504013-pardubice-0029-1-dm.game` | pardubice `lmx/results/0029.game` | 0504013 | Team deathmatch (team) | 11/2 | pod hits; GROUP metadata |
| `evo5-0504013-pardubice-0036-1-dm.game` | pardubice `lmx/results/0036.game` | 0504013 | Team deathmatch (team) | 14/5 | pod hits; GROUP metadata |
| `evo5-0504013-pardubice-0051-brain-rot-team.game` | pardubice `lmx/results/0051.game` | 0504013 | Team deathmatch (team) | 10/5 | pod hits |
| `evo5-0504013-pardubice-0054-2-dm.game` | pardubice `lmx/results/0054.game` | 0504013 | Deathmatch (solo) | 2/1 | GROUP metadata |
| `evo5-0504013-pardubice-0061-2-dm.game` | pardubice `lmx/results/0061.game` | 0504013 | Deathmatch (solo) | 7/1 | pod hits; GROUP metadata |
| `evo5-0504013-pardubice-0105-2-dm.game` | pardubice `lmx/results/0105.game` | 0504013 | Deathmatch (solo) | 10/1 | short game (4 s of 900 s); pod hits; GROUP metadata |
| `evo5-0504013-pardubice-0120-1-dm.game` | pardubice `lmx/results/0120.game` | 0504013 | Team deathmatch (team) | 6/6 | pod hits; GROUP metadata |
| `evo5-0504013-pardubice-0154-1-dm.game` | pardubice `lmx/results/0154.game` | 0504013 | Team deathmatch (team) | 9/2 | pod hits; GROUP metadata |
| `evo5-0504013-pardubice-0178-2-dm.game` | pardubice `lmx/results/0178.game` | 0504013 | Deathmatch (solo) | 10/1 | unfinished (no results) |
| `evo5-0504013-pardubice-0187-1-dm.game` | pardubice `lmx/results/0187.game` | 0504013 | Team deathmatch (team) | 7/3 | pod hits; GROUP metadata |
| `evo5-0504013-pardubice-0222-1-dm10.game` | pardubice `lmx/results/0222.game` | 0504013 | Team deathmatch (team) | 10/5 |  |
| `evo5-0504013-pardubice-0256-3-tma-bm.game` | pardubice `lmx/results/0256.game` | 0504013 | TMA (team) | 6/2 |  |
| `evo5-0504013-pardubice-0271-3-s-tma-bm.game` | pardubice `lmx/results/0271.game` | 0504013 | TMA solo (solo) | 7/1 | GROUP metadata |
| `evo6-0602022-fs-0045-09-knp-10-bm.game` | fsTs (FUNSPACE) `lmx6/results/0045.game` | 0602022 | Team deathmatch (team) | 7/3 | short game (435 s of 600 s); GROUP metadata; warnings: null property read |
| `evo6-0602022-fs-0115-04-t-survival-bm.game` | fsTs (FUNSPACE) `lmx6/results/0115.game` | 0602022 | Team survival (team) | 8/4 | short game (301 s of 900 s); GROUP metadata; recalculation changes scores; warnings: null property read |
| `evo6-0602022-fs-0126-01-t-dm-13-bm.game` | fsTs (FUNSPACE) `lmx6/results/0126.game` | 0602022 | Team deathmatch (team) | 2/2 | short game (15 s of 780 s); GROUP metadata; warnings: null property read |
| `evo6-0602022-fs-0174-02-s-dm-bm.game` | fsTs (FUNSPACE) `lmx6/results/0174.game` | 0602022 | Deathmatch (solo) | 5/1 | GROUP metadata; warnings: null property read |
| `evo6-0602022-fs-0303-05-zakladny-mz.game` | fsTs (FUNSPACE) `lmx6/results/0303.game` | 0602022 | Základny (team) | 10/2 | short game (44 s of 600 s); bonuses; GROUP metadata; recalculation changes scores; warnings: null property read |
| `evo6-0602022-fs-0309-01-t-tma-13-bm.game` | fsTs (FUNSPACE) `lmx6/results/0309.game` | 0602022 | TMA (team) | 11/5 | bonuses; GROUP metadata; recalculation changes scores; warnings: null property read |
| `evo6-0602022-fs-0329-01-t-dm-bm.game` | fsTs (FUNSPACE) `lmx6/results/0329.game` | 0602022 | Team deathmatch (team) | 15/3 | GROUP metadata; warnings: null property read |
| `evo6-0602022-fs-0335-01-t-tma-10.game` | fsTs (FUNSPACE) `lmx6/results/0335.game` | 0602022 | TMA (team) | 5/2 | unfinished (no results); GROUP metadata |
| `evo6-0602022-fs-0408-01-t-dm-bm-h3s.game` | fsTs (FUNSPACE) `lmx6/results/0408.game` | 0602022 | Team deathmatch (team) | 9/3 | bonuses; GROUP metadata; recalculation changes scores; warnings: null property read |
| `evo6-0602022-fs-0423-01-t-dm-13-bm.game` | fsTs (FUNSPACE) `lmx6/results/0423.game` | 0602022 | Team deathmatch (team) | 6/6 | GROUP metadata; warnings: null property read |
| `evo6-0602022-fs-0510-12-gladiator-10-bm.game` | fsTs (FUNSPACE) `lmx6/results/0510.game` | 0602022 | Deathmatch (solo) | 8/1 | GROUP metadata; warnings: null property read |
| `evo6-0602022-fs-0589-01-t-dm-13-bm.game` | fsTs (FUNSPACE) `lmx6/results/0589.game` | 0602022 | Team deathmatch (team) | 8/2 | GROUP metadata; warnings: null property read |
| `evo6-0602022-fs-0664-10-t-revolver-10-bm.game` | fsTs (FUNSPACE) `lmx6/results/0664.game` | 0602022 | Team deathmatch (team) | 8/2 | GROUP metadata; warnings: null property read |
| `evo6-0602022-fs-0755-08-barvicky.game` | fsTs (FUNSPACE) `lmx6/results/0755.game` | 0602022 | Barvičky (team) | 8/1 | short game (107 s of 900 s); GROUP metadata; warnings: null property read |
| `evo6-0602022-fs-0892-06-csgo.game` | fsTs (FUNSPACE) `lmx6/results/0892.game` | 0602022 | CSGO (team) | 12/2 | short game (131 s of 900 s); GROUP metadata; warnings: null property read |
| `evo6-0602022-pisek-0008-01-t-dm-bm.game` | lapTs (Písek) `lmx6/results/0008.game` | 0602022 | Team deathmatch (team) | 9/3 | GROUP metadata; warnings: null property read |
| `evo6-0602022-pisek-0052-02-s-dm-bm.game` | lapTs (Písek) `lmx6/results/0052.game` | 0602022 | Deathmatch (solo) | 2/1 | GROUP metadata; warnings: null property read |
| `evo6-0602022-pisek-0111-05-zakladny-mz.game` | lapTs (Písek) `lmx6/results/0111.game` | 0602022 | Základny (team) | 8/2 | bonuses; GROUP metadata; recalculation changes scores; warnings: null property read |
| `evo6-0602022-pisek-0165-01-t-dm-bm-h3s.game` | lapTs (Písek) `lmx6/results/0165.game` | 0602022 | Team deathmatch (team) | 7/2 | bonuses; GROUP metadata; recalculation changes scores; warnings: null property read |
| `evo6-0602022-pisek-0170-01-t-tma-13-bm.game` | lapTs (Písek) `lmx6/results/0170.game` | 0602022 | TMA (team) | 8/2 | bonuses; GROUP metadata; recalculation changes scores; warnings: null property read |
| `evo6-0602022-pisek-0223-01-t-dm-10-bm.game` | lapTs (Písek) `lmx6/results/0223.game` | 0602022 | Team deathmatch (team) | 8/4 | short game (309 s of 600 s); GROUP metadata; warnings: null property read |
| `evo6-0602022-pisek-0331-06-csgo.game` | lapTs (Písek) `lmx6/results/0331.game` | 0602022 | CSGO (team) | 9/2 | short game (121 s of 900 s); GROUP metadata; warnings: null property read |
| `evo6-0602022-pisek-0427-04-s-survival-bm.game` | lapTs (Písek) `lmx6/results/0427.game` | 0602022 | Survival (solo) | 5/1 | GROUP metadata; recalculation changes scores; warnings: null property read |
| `evo6-0602022-pisek-0554-01-t-dm-bm.game` | lapTs (Písek) `lmx6/results/0554.game` | 0602022 | Team deathmatch (team) | 10/2 | unfinished (no results) |
| `evo6-0602022-pisek-0640-07-apokalypsa.game` | lapTs (Písek) `lmx6/results/0640.game` | 0602022 | Apokalypsa (team) | 8/1 | short game (374 s of 900 s); GROUP metadata; warnings: null property read |
| `evo6-0602022-pisek-0653-01-t-dm-13-bm.game` | lapTs (Písek) `lmx6/results/0653.game` | 0602022 | Team deathmatch (team) | 8/2 | GROUP metadata; warnings: null property read |
| `evo6-0602022-pisek-0692-01-t-dm-13-bm.game` | lapTs (Písek) `lmx6/results/0692.game` | 0602022 | Team deathmatch (team) | 18/3 | GROUP metadata; warnings: null property read |
| `evo6-0602022-pisek-0865-08-barvicky.game` | lapTs (Písek) `lmx6/results/0865.game` | 0602022 | Barvičky (team) | 11/1 | short game (166 s of 900 s); GROUP metadata; warnings: null property read |
| `evo6-0602022-pisek-0867-04-t-survival-bm.game` | lapTs (Písek) `lmx6/results/0867.game` | 0602022 | Team survival (team) | 11/2 | short game (665 s of 900 s); GROUP metadata; recalculation changes scores; warnings: null property read |

#### EVO-6 score differences between recalculation and the console file

Several EVO-6 fixtures have a `recalculated` score that differs from the `parsed` (console file) score. The cause is
under investigation (owner, 21 Dec 2026); the owner's first explanation was "These custom modes have additional score
bonuses that live only in LAC and are intentional (bonus for surviving, etc.)", but in nearly all of these fixtures the
recalculated score is the lower one. The golden files pin the differences as they are.

Difference = recalculated score minus file score, over the players / teams whose score changes (changed / all):

| Fixture | Mode | Players | Teams |
|---|---|---|---|
| `evo6-0602022-fs-0115-04-t-survival-bm` | Team survival | 7/8, -1000 to 0 | none |
| `evo6-0602022-fs-0303-05-zakladny-mz` | Základny | 10/10, -150 to -75 | 2/2, -750 to -375 |
| `evo6-0602022-fs-0309-01-t-tma-13-bm` | TMA | 8/11, -300 to 0 | 5/5, -525 to -75 |
| `evo6-0602022-fs-0408-01-t-dm-bm-h3s` | Team deathmatch `H3S` | 8/9, -1125 to 0 | 3/3, -3525 to -75 |
| `evo6-0602022-pisek-0111-05-zakladny-mz` | Základny | 8/8, -150 to -75 | 2/2, -600 to -525 |
| `evo6-0602022-pisek-0165-01-t-dm-bm-h3s` | Team deathmatch `H3S` | 7/7, -1200 to -75 | 2/2, -1950 to -1575 |
| `evo6-0602022-pisek-0170-01-t-tma-13-bm` | TMA | 3/8, -300 to 0 | 1/2, -450 to 0 |
| `evo6-0602022-pisek-0427-04-s-survival-bm` | Survival (solo) | 3/5, -1000 to 0 | none |
| `evo6-0602022-pisek-0867-04-t-survival-bm` | Team survival | 3/11, -1000 to 0 | none |

The earlier EVO-6 fixtures differ too:

| Fixture | Mode | Players | Teams |
|---|---|---|---|
| `evo6-0602022-zakladny-05-zakladny-mz` | Základny | 5/14, -75 to 0 | 1/2, -375 to 0 |
| `evo6-0602022-0010-new-team-play` | New Team Play | 1/2, 0 to +125 | 1/1, +125 |
| `evo6-0602016-0003-1-solo-action`, `evo6-0602016-0021_archive-1-solo-action` | Solo Action | 4/9, -225 to +25 | 1/1, -350 |
| `evo6-0602018-0251-1-solo-action` | Solo Action | 4/6, -525 to 0 | 1/1, -1125 |

#### Clock-2000 fixtures

`evo6-0602022-pisek-0554-01-t-dm-bm.game` and `evo5-0504013-pardubice-0178-2-dm.game` have `20000101000000` in every
GAME and TIMING date: the console never set its clock for these games and they were never played. The importer does
not import such files, for EVO-5 and EVO-6: it skips a file when it has a GAME record and every date (GAME load and
download, TIMING play start, play end and real end) is empty or on 2000-01-01 at any time of the day (a console whose
clock runs from 2000-01-01 writes e.g. `20000101003015`). The skip has the `clock-2000` event and is logged (see
`ImportResultFileCommandHandler`). A game with at least one real date, such as a game that is only loaded and has its
real load date, is imported as before.

### Not included

* `lmx/results/simulated.game` (EVO-6, written by the game simulator, metadata refers to a tournament): parsing it
  loads the tournament from the database (`App\Competition` result parser extension). Any file whose
  metadata names a tournament needs the database and cannot be a fixture of this suite.
* The ~340 other EVO-5 files are variations of the same modes and console versions.
* The existing `results-test/*_archive.game` + `.out.json` pairs stay as they are (`ResultParserTest`).
