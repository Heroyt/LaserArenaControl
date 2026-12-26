# Prepared games sent by the FUNSPACE backend

Request bodies for `POST /prepared` exactly as the FUNSPACE venue backend builds them. They are replayed by
`tests/Integration/PreparedGamesContractTest.php`, the compatibility contract for that external client.

- **Source:** `backend/app/services/laser.py` (`build_game()`, `send()`, `test_connection()`) and `docs/LAC-API.md` in
  the `funspace-nfc` repository, branch `main`, commit `d89a9323c92f080f5b4d93b577c5291a188569f0` (2026-12-16).
- **Produced by:** calling that commit's `build_game(rt, players)` with the settings and players below and writing the
  returned dict as JSON (`ensure_ascii=False`, indented; the client sends the same JSON compactly).
- The backend never sends `teams`, `music`, `code` or `table`; the fixtures neither.

| File | `rt` (`lac_system_id`, `lac_mode_id`, `lac_mode_name`) | Players | Shows |
|---|---|---|---|
| `single-player.json` | `1`, `5`, `Team deathmatch` | vest 1 | the smallest game |
| `players-no-group.json` | same | vests 1, 7, 12, no group | no `group` key; players keyed by vest, not renumbered |
| `new-group-by-name.json` | same | vests 1, 2, 7 in two groups | `group: {id: -1, name}` with the names joined by `, ` |
| `no-system.json` | `""`, `5`, `Team deathmatch` | vests 1, 2 | no `system` key |
| `empty-mode.json` | `1`, `""`, `""` | vests 1, 2 | `mode: {}`, which must stay an object |
| `mode-name-only.json` | `1`, `""`, `Team deathmatch` | vests 1, 2 | `mode: {name}` without an id |
| `mode-id-only.json` | `1`, `5`, `""` | vests 1, 2 | `mode: {id}` without a name |
| `diacritics-long-names.json` | `1`, `5`, `Team deathmatch` | vests 3, 4, 5, names of 19-20 characters | diacritics and names over the console's 12 characters |
| `group-name-truncated-to-100.json` | `1`, `5`, `Team deathmatch` | vests 1-4 in four groups with diacritics | the group names joined by `, ` (134 characters) cut by `build_game()` to exactly 100 |

When `build_game()` changes in `funspace-nfc`, regenerate the fixtures, update the commit above and let the contract
test show what the device API has to keep.

## Running the contract tests

They are integration tests: they go through the real application (`Tests\Support\InProcessClient` does what the
RoadRunner HTTP worker does for a request) and write to the `prepared_games` table, so they need MariaDB with the LAC
schema and Redis (the cache). Only the games the tests create are removed again.

```shell
composer test:db -- --filter PreparedGamesContractTest
```

`composer test:db` starts both for the run ([README](../../../README.md#useful-commands)). To run the tests on a
database of your own, install it with `LAC_TEST_DB=1 LIGA_API_URL=http://127.0.0.1:9/ php bin/console install`
(`LIGA_API_URL` keeps the install from seeding the live LaserLiga) and run `composer test:integration`. Tests that
change the schema run only on a database whose name ends with `_test`, so they never touch the `lac` database of an
installation or of the development stack.
