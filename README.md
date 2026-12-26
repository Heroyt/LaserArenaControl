# Laser arena control

Vojík Tomáš <xvojik00@stud.vutbr.cz>, <vojik@wboy.cz>

## Branches

| Branch | Role | Takes |
|---|---|---|
| `stable` | Production line. Arenas with `LAC_VERSION=stable` pull it at container start (`start.sh`) | Hotfixes and security fixes only |
| `staging` | Pre-release line of the current stack (`LAC_VERSION=staging`) | Fixes that are tried before `stable` |
| `next` | Integration branch of the přestavba programme (PHP 8.6, new LSR, game rework, the new deploy). It becomes the main branch after the release; releases are then tagged on it | All programme work, by pull request |
| `master` | Unused: nothing builds or deploys from it. To be removed | — |

`LAC_VERSION` may also name a release: `0.6.0` runs the tag `v0.6.0` at every start, and `LAC_MODELS_VERSION`, when
set, the models' tag of that number. The in-app update does not work on a fixed version.

The image of `next` runs PHP 8.6 and is not published yet: Jenkins will build it and publish it to a public registry of
eSoul. `latest`, `roadrunner` and `roadrunner-latest` on Docker Hub hold the code of `stable` on PHP 8.4 and are built by the
workflow on that branch until the last installation has been moved ([ADR 0006](docs/adr/0006-php-8-6.md)).

- A hotfix goes to `stable` and is merged forward into `staging` and `next`.
- `stable` and `staging` are merged forward into `next` every week, so `next` never falls behind production.
- Programme work never goes to `stable` or `staging`; nothing from `next` reaches an arena before the release.

## Installation

An arena will run the production images: see [docker/README.md](docker/README.md). What follows is for running the
checkout itself.

Set the database password in `DB_PASSWORD` (there is no default, see `.env.example`).

Then set up the app's config file.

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
(both start scripts clean the container on every start).

| Variable | Parameter | Type | Default |
|---|---|---|---|
| `DB_HOST` | `db.host` | string | `db` |
| `DB_PORT` | `db.port` | int | `3306` |
| `DB_DATABASE`, `DB_NAME` (wins) | `db.database` | string | `lac` |
| `DB_USER` | `db.user` | string | `root` |
| `DB_PASSWORD` | `db.password` | string | none: an installation must set it |
| `REDIS_HOST` | `redis.host` | string | `redis` |
| `REDIS_PORT` | `redis.port` | int | `6379` |
| `GOTENBERG_HOST` | `gotenberg.host` | string | `gotenberg` |
| `GOTENBERG_PORT` | `gotenberg.port` | int | `3000` |
| `GAMES_SYNC_LIMIT` | `gamesSync.limit` | int | `200` |
| `GAMES_SYNC_TIMEOUT` | `gamesSync.timeout` | float (seconds) | `20.0` |
| `FAIR_TEAMS_MAX_ITERATIONS` | `fairTeams.maxIterations` | int | `1000` |
| `FAIR_TEAMS_MAX_ITERATIONS_WITHOUT_IMPROVEMENT` | `fairTeams.maxIterationsWithoutImprovement` | int | `100` |
| `RR_MEMORY_GUARD` | `rrMemoryGuard` | float (share of `memory_limit`) | `0.8` |

The mapping lives in `App\Core\Di\EnvironmentParameters::MAP`. There is no default database password: an installation
names it in `DB_PASSWORD` or in `private/config.neon`. Without one it cannot connect.

These variables were already read at runtime (through `Lsr\Core\Config`) and are unchanged: `FEATURE_<NAME>`
(`liga`, `tournaments`, `preparedgames`, `event_server`, `control`, `gates`, `groups`, `tables`, `rtsp`),
`RESULT_IMPORT_PROCESSING_TTL`, `RESULT_IMPORT_QUEUED_TTL`, `MUSIC_LOAD_ASYNC`.

### Events (Mercure)

Events for the screens go through a [Mercure](https://mercure.rocks) hub (`dunglas/mercure` 1.x). The development
compose file runs one and nginx proxies it at `/.well-known/mercure`; without a hub LAC works, only without live
updates.

| Variable | Default | |
|---|---|---|
| `MERCURE_PUBLISHER_JWT_KEY` | none | The hub's publisher key (at least 32 random characters). Without it nothing is published. |
| `MERCURE_URL` | `http://mercure/.well-known/mercure` | The hub as LAC reaches it. |
| `MERCURE_PUBLIC_URL` | `/.well-known/mercure` | The hub as browsers reach it. |

The hub needs the same publisher key, `MERCURE_SUBSCRIBER_JWT_KEY`, `MERCURE_TRUSTED_ISSUERS=urn:laser-arena-control`
and `MERCURE_EXTRA_DIRECTIVES` with `anonymous` and `resource_identifier https://laser-arena-control.invalid/mercure`
(see `docker-compose-dev.yml`).

### LaserLiga outbox

| Variable | Default | |
|---|---|---|
| `LIGA_OUTBOX` | `false` | Games, music modes and vests are queued in the `liga_outbox` table and sent by the scheduler with retries, instead of directly; tournaments are still sent directly. Needs `bin/console install` (creates the table). |

### OpenTelemetry

Traces, metrics and log records of level `warning` and above of web requests, RoadRunner jobs, the scheduler, CQRS and
console commands go to an OTLP/HTTP collector through `lsr/otel`. **Off unless `OTEL_EXPORTER_OTLP_ENDPOINT` is set**
(and `OTEL_SDK_DISABLED` is not). The Prometheus metrics of RoadRunner stay beside it. The standard `OTEL_*` variables
configure it; set them in the environment of the `php` container, for the web workers and the scheduler alike.

- Name the arena in `OTEL_RESOURCE_ATTRIBUTES` (e.g. `lac.arena=pisek`); the service name is `laser-arena-control`.
- What leaves is listed, everything else is dropped. Spans and metrics name the route pattern (`/results/{code}`),
  never the path or query, and no SQL; of an exception the class and the trace, never the message. A log record is
  exported as its listed message template (`LogRedactionFilter::MESSAGES`, otherwise `Message not exported`), the
  place in the code that logged it, the context keys `attempt`, `kind`, `status` and `system`, and the class, code and
  trace places of an exception. A new log message or span attribute is exported only once it is listed.
- Metrics are exported with delta temporality. A backend that wants cumulative series (Prometheus) needs the
  `deltatocumulative` processor in the collector. `service.instance.id` is `<host>:<mode>-<n>` (`http`, `jobs`, `cli`):
  a numbered slot that the next process takes over, so restarting workers do not add series. Sum over it.
- The variables are read when the DI container is compiled, like the ones above: restart the container after a change.
- A collector that does not answer is not retried; the export gives up after 250 ms and pauses, 5 s up to 5 min. What
  would have been sent in a pause is dropped, the metric increments of that time too.

Gauges for alerts, reported every minute by the scheduler:

| Metric | Alert when |
|---|---|
| `lac.agent.offline` (of `lac.agent.registered`) | above 0 while the arena is open |
| `lac.import.pending` by `lac.import.state` (result files of the last day: queued, processing, failed) | above 0 for 15 min |
| `lac.outbox.pending`, `lac.outbox.failing`, `lac.outbox.oldest.age` (s; only with `LIGA_OUTBOX`) | the age is above 1 h |
| `lac.certificate.expires_in` (s; only with `LAC_TLS_CERT`, the PEM file of the arena's certificate) | below 14 days |

A failing scheduled job counts in `lsr.scheduler.executions` with `lsr.operation.outcome=failure`.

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

Runs unit tests. They need no database.

```shell
$ composer test:db
$ composer test:db -- --filter LigaApiTest
```

Runs the tests that need a database (`tests/Integration`, or the tests the arguments name) on macOS or Linux:
`bin/test-db.sh` starts a throwaway MariaDB 10.6 and Redis in Docker on free ports, installs the schema, runs PHPUnit
and removes the containers again, also after Ctrl+C. It works on a temporary copy of the checkout with its uncommitted
changes, so it writes nothing into the checkout (your `private/config.neon` is neither read nor changed) and several
runs can go at once. It needs Docker, PHP with the extensions of `composer.json`, the submodules, `composer install`
and the built frontend (`pnpm install && pnpm build`). `UPDATE_PAGE_GOLDEN=1 composer test:db` records the pages of
`tests/Golden/pages/` again. CI does not run these tests: run them before a change is published.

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

## How to move a page to Vue

The Latte pages keep working beside the Vue pages; a moved page replaces the Latte one (no switch).

1. **Components first**: the page is built only from components seen and approved in Storybook (`pnpm run storybook`).
   UI comes from `@/design-system`; the rules are in `docs/design-system/`.
2. **Controller**: extend `App\Http\Inertia\VuePageController` and return `$this->vuePage('settings/Packs', [...])` with typed
   props (never a prop named `app`, `page` or `request`: Inertia drops them; the shell's own prop is `shell`).
3. **Route**: add `->middleware($this->serviceRef(InertiaMiddleware::class))` to the page's routes only.
4. **Page**: `assets/js/pages/settings/Packs.vue`, types of its props in `assets/js/payload/types.ts`. Latte pages are linked with
   plain `<a>`, Vue pages with Inertia's `Link`.
5. **Texts**: Czech source in `texts/catalog/<page>.neon`, then `php bin/texts.php import <msgctxt>...` takes the existing
   translations from `languages/`; fill what it lists as missing in `texts/languages/<locale>/LC_MESSAGES/vue.po` (all seven
   languages, or the build fails). Leave the gettext files alone: the Latte pages may still use them.
6. **Shared logic**: `useConsoleControl`, `useLacEvents`, `useNotifications`, `useBusy` in `assets/js/composables`.
7. **Remove** the Latte template, its script and SCSS. Check with `composer test`, `composer phpstan`, `composer cs`,
   `pnpm test`, `pnpm run tsc`, `pnpm run eslint`, `pnpm run format:check`, `pnpm run stylelint` and `pnpm run build`.

