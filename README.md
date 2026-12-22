# Laser arena control

Vojík Tomáš <xvojik00@stud.vutbr.cz>, <vojik@wboy.cz>

## Branches

| Branch | Role | Takes |
|---|---|---|
| `stable` | Production line. Arenas with `LAC_VERSION=stable` pull it at container start (`start.sh`) | Hotfixes and security fixes only |
| `staging` | Pre-release line of the current stack (`LAC_VERSION=staging`) | Fixes that are tried before `stable` |
| `next` | Integration branch of the přestavba programme (PHP 8.6, new LSR, game rework, the new deploy). It becomes the main branch after the release; releases are then tagged on it | All programme work, by pull request |
| `master` | Unused: nothing builds or deploys from it. To be removed | — |

- A hotfix goes to `stable` and is merged forward into `staging` and `next`.
- `stable` and `staging` are merged forward into `next` every week, so `next` never falls behind production.
- Programme work never goes to `stable` or `staging`; nothing from `next` reaches an arena before the release.

## Installation

First, you need to set up the app's config file.

Copy the `/private/config_dummy.ini` file to `/private/config.ini` and change the necessary DB connection configuration.

Then, install the application by calling:

```shell
$ composer install-app
```

This will install all dependencies, build webpack assets (css and js), create all DB tables and seed it with starting
data.

Lastly, you can start the PHP server with:

```shell
$ composer serve
```

*(You don't have to start the server if you have Apache setup already)*

## Configuration

The DI container is configured by the files listed in `config/services.php`. Later files override the earlier ones:

1. `config/di/constants.php` – paths and the debug flag (`constants.*` parameters).
2. `config/di/services.neon` (production) or `config/di/servicesDebug.neon` (debug), both only include
   `config/di/services-common.neon`, which lists the rest:
   - `config/di/extensions/<package>.neon` – one file per package extension (`lsr`, `routing`, `scheduler`,
     `roadrunner`, …) with the extension's options;
   - `config/di/configs/*.neon` – one file per concern (database, Redis, results, gate, jobs, …) with its services and
     the default parameters.
3. `config/di/environment.php` – the environment variables from the table below.
4. `config/di/services.local.neon` – optional, git-ignored, machine-local overrides.
5. `private/config.neon` – optional, git-ignored, machine-local overrides (DB connection, …). It is read last, so it
   wins over the environment variables.

`private/config.ini` (the `General` section: debug mode, translations, …) is read as before.

### Environment variables

Every variable is optional. A variable that is not set (or is empty) leaves the default of the parameter, so an
installation without them behaves as before. A value of the wrong type (e.g. `GOTENBERG_PORT=web`) stops the container from
compiling. The values are read when the container is compiled; after changing them run `bin/console cache:clean -d`
(`start.sh` cleans the container on every start).

| Variable | Parameter | Type | Default |
|---|---|---|---|
| `REDIS_HOST` | `redis.host` | string | `redis` |
| `GOTENBERG_HOST` | `gotenberg.host` | string | `gotenberg` |
| `GOTENBERG_PORT` | `gotenberg.port` | int | `3000` |
| `GAMES_SYNC_LIMIT` | `gamesSync.limit` | int | `200` |
| `GAMES_SYNC_TIMEOUT` | `gamesSync.timeout` | float (seconds) | `20.0` |
| `FAIR_TEAMS_MAX_ITERATIONS` | `fairTeams.maxIterations` | int | `1000` |
| `FAIR_TEAMS_MAX_ITERATIONS_WITHOUT_IMPROVEMENT` | `fairTeams.maxIterationsWithoutImprovement` | int | `100` |
| `RR_MEMORY_GUARD` | `rrMemoryGuard` | float (share of `memory_limit`) | `0.8` |

The mapping lives in `App\Core\Di\EnvironmentParameters::MAP`. The database connection is deliberately not in it:
the compose files set `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USER` and `DB_PASSWORD`, but they have never been read
(the connection comes from the `db.*` defaults or `private/config.neon`), so they stay ignored until it is decided to
honour them.

These variables were already read at runtime (through `Lsr\Core\Config`) and are unchanged: `FEATURE_<NAME>`
(`liga`, `tournaments`, `preparedgames`, `event_server`, `control`, `gates`, `groups`, `tables`, `rtsp`), `EVENT_URL`,
`EVENT_SERVER_PORT`, `RESULT_IMPORT_PROCESSING_TTL`, `RESULT_IMPORT_QUEUED_TTL`, `MUSIC_LOAD_ASYNC`.

### LaserLiga outbox and background jobs

| Variable | Default | |
|---|---|---|
| `LIGA_OUTBOX` | `false` | Games, tournaments, music modes and vests are queued in the `liga_outbox` table and sent by the scheduler with retries, instead of directly. Needs `bin/console install` (creates the table). |
| `RR_JOBS_DRIVER` | `memory` (`boltdb` in `docker/Dockerfile`) | `boltdb` keeps waiting background jobs in `temp/jobs` over a restart. Older velox-built images have no such driver. |

## Useful commands

```shell
$ composer build
```

Installs composer dependencies, installs npm dependencies, builds webpack assets.

```shell
$ composer build-production
```

Installs composer dependencies, installs npm dependencies, builds webpack assets and removes dev-dependencies.

```shell
$ composer install-app
```

Runs `composer build` and installs database - creating DB tables and seeding some data.

```shell
$ composer test
```

Runs unit tests.

```shell
$ composer serve
```

Starts PHP server on port `8000`.

```shell
$ composer docs
```

Generates doxygen API docs.

```shell
$ npm run build
```

Builds webpack assets in production mode.

```shell
$ npm run build-dev
```

Builds webpack assets in development mode.

```shell
$ npm run watch
```

Builds webpack assets. Watches assets changes and auto-builds on save.
