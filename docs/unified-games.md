# Moving a screen to the unified game tables

The application is switching from the per-system game tables (`evo5_*`, `evo6_*`) to the unified tables of
`lsr/lg-domain`. One switch chooses for the whole application: `LAC_UNIFIED_GAMES`, off by default. With it on, the
games must have been migrated (`games:migrate --write`). The old code and the switch go away once every screen and
writer has moved.

## 1. Switch

Inject `App\Game\Application\UnifiedGamesSwitch` and part the two paths once, at the entry of the action, screen or job.
Do not read the variable or the parameter anywhere else. With the switch off, the queries, classes used and output stay
exactly as they were.

## 2. Service

Read through `src/Game/Application/Query/` (inject the interface):

| Interface | For |
|---|---|
| `GameReader` | Whole games (`StoredGame`: the domain `Game` and the legacy mode number), one or a filtered page of them |
| `GameIndex` | Rows of a list, counts, games per day |
| `GameStatistics` | Totals, best players, places among a day's players, music counts |
| `RegressionData` | The samples the regression models are fitted on |

`GameFilter` says which games. A call costs a fixed number of queries, however many games it returns. Only
`GameIndex::countsPerDay()` is cached; a screen caches what it renders, with the tags the writers clean
(`games`, `games/<code>`, `games/<day>`, `games/<month>`). A writer of games cleans `GameIndex::CACHE_TAGS` and stores
the game's mode number in `game_legacy_modes` (`DibiModeNumbers::store()`).

A screen whose templates read the legacy game models gets the same games from `App\Game\Application\View\GameViews`:
a `GameView` has the member names of the legacy models (`$game->players`, `$player->favouriteTarget`,
`$game->mode->getWin($game)`, `$game::SYSTEM`), so one template shows either. A template that asks for a class
(`instanceof`) names the view beside the model. Missing a member? Add it to the view, with its value compared to the
legacy model in `tests/Integration/GameViewsTest.php`.

Missing something? Add it to one of these interfaces, with a test against the legacy values in
`tests/Integration/GameQueriesTest.php`.

### Legacy JSON and LaserLiga

Where the old format is still read (LaserLiga's v1 API, LAC's own API), build it with
`App\Game\Application\LegacyFormat\LegacyGameData`: `of()`/`ofAll()` give what `Game::jsonSerialize()` gave, byte for
byte after the application's serializer, including its faults (players of one name in one team are one entry without a
name or counts). Send stored games to LaserLiga with `App\Services\LaserLiga\StoredGameSender`: `send()` marks what
LaserLiga accepted, `resend()` takes the mark back and sends or queues the game again. A writer of games calls
`LaserLigaOutbox::enqueueGame()` in its transaction; the send right after an import passes `linkPlayers: false`, as
the legacy import sent every vest.

## 3. Golden test

`composer test:db` renders the recorded pages (`tests/Golden/pages/`, group `golden`) twice: as before, and with the
switch on, on the same games migrated without recalculation and with the legacy games deleted
(`tests/Support/Pages/UnifiedPageRun.php`). A page that shows a game cannot take it from the legacy tables then. A page
that asks about no game (a day without games, an empty state) can pass while it still reads them, so check the queries
(`PageProbe::$queries`) of a page you move for `evo5_` and `evo6_`.

- Every page that cannot pass yet is listed in `tests/Support/Pages/UnmovedPages.php`. Remove the lines of the pages you
  move. The second run fails when a listed page passes.
- A new recorded page goes through `PageGolden::page()` in a test of group `golden`. Record it with
  `UPDATE_PAGE_GOLDEN=1`, which records from the legacy tables only.
- A request that only prepares the test's data passes `prepare: true` to `PageProbe::get()`.
- Gate results screens can pass while unmoved: they render the game stored by "show on the gate", not the tables. Move
  what stores it too.
- The migration makes a game that nobody played in a team a solo game, so such a page may differ from its recording.
  Get the difference approved before recording one for the second run.

## 4. Query count

Assert the number of queries of the moved page in its golden test, or in a query-count test of group `golden`: the
second run must not cost more than the first. Where the two differ, say both (`PageGolden::unified() ? … : …`).

## Example

The calendar of the staff's game list: `App\Http\Controllers\GamesList::show()` (switch and `GameIndex`) and
`GameListsTest::the_calendar_of_the_staff_list_counts_the_finished_games_of_every_day` (golden file and query count in
both runs).

## The import

With the switch on, result files are stored by `App\Game\Application\UnifiedImport`, from `ResultFileImporter`.

- A file written again finds its game by the start (also `timing.before` later), and one import at a time looks and
  writes (a lock of the database connection): nothing in the schema refuses a second game with the same start.
- The stored game keeps its ids and code, the mode and group (`StaffChoices`, the one place of that rule), and the
  players, teams and hits the file no longer has, as the legacy tables keep them. The file renews the results; where the
  mode was changed by hand, the scores are counted by that mode.
- There is no rule about games that look solo: a team game stays one until the staff changes it.
- What a save of a legacy game writes beside it (table link, tournament match, LaserLiga outbox) is written by the same
  game data extensions, in the same transaction.

## Game API with the switch on

`GET /api/games` and `GET /api/games/{code}` answer with the same keys as before. A game is identified by its `code`,
which the migration keeps. `id_game` (rows), `id` (whole game) and the ids of its players and teams, also in
`hitPlayers`, are ids of the unified tables: they differ from the legacy ids and are unique across the systems, and
`orderBy=id_game` sorts by them. `POST /gate/set/{system}` and `POST /gate/loaded/{system}` take the same id.

No consumer outside this application was found to read them: the new game page reads the list by code, the console's
scripts and the agent read no games, the venue backend that sends prepared games only writes, and LaserLiga gets games
pushed. A consumer that stored a legacy id finds the new one in `game_legacy_ids`.
