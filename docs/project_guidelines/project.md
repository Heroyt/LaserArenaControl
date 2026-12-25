# Project guidelines - LaserArenaControl

Rules of this repository that add to the managed guidelines. Recorded exceptions are in [../adr/index.md](../adr/index.md).

## Two frontends

- Old pages are Latte templates with Bootstrap 5, SCSS and TypeScript built by esbuild. They are maintained in that style until the page moves; the rules of [frontend.md](frontend.md) do not apply to them.
- New pages are Vue on the eSoul kit and follow [frontend.md](frontend.md). A Vue page replaces the old one in the same release: there is no switch between them and the two versions do not live side by side.
- Printing stays in Latte ([ADR-0001](../adr/0001-printing-stays-in-latte.md)).
- Vue pages support Chrome and iPad: the browser rule of frontend.md, without an exception ([ADR-0009](../adr/0009-vue-pages-follow-the-browser-rule.md)).
- **Target.** Every page except printing is a Vue page on the kit. The code does not do this yet: `templates/`, `assets/js`, `assets/scss` (No issue).

## Accounts and devices

- LAC has no user accounts. Do not add sign-in or roles without a new decision.
- Devices and the LaserMaxx PC agent authenticate with API tokens.

## Forms

- **Target.** Issue [#92](https://github.com/eSoul-cz/LaserArenaControl/issues/92).

## Cache

- **Target.** Valkey replaces KeyDB with the new delivery ([deployment.md](deployment.md#cache)). The code does not do this yet: `docker-compose-template.yml`, `docker-compose-dev.yml` (No issue).

## Texts

- A page that moves to Vue takes its texts from the gettext files into `lsr/text-catalog` (NEON source, typed keys) in the same change.
- Latte pages keep gettext (`languages/`) until they move.

## Commands

- The installer is `php bin/console install` (not `app:install`).
- Golden files (`tests/Golden/`, see its README): an intended change of results is recorded with `composer golden:update`, and the diff is reviewed in the pull request. Result files are added only with `composer golden:add -- <file.game>`, never copied raw.
- Do not run install or update commands that fetch from the network or change many dependency files without asking.

## Dependency injection

- **Target.** Controllers, services and handlers get dependencies by constructor injection ([architecture.md](architecture.md#dependency-injection)). The code does not do this yet: `App::getService()` calls in `src/Http`, `src/Services`, `src/CQRS`, `src/Arena` and `src/Competition` (No issue).

## Data at every start

- **Target.** The guidelines get a rule for software installed at the customer's site. Today [security-and-data.md](security-and-data.md#production-access), which no ADR can except, expects a person to run a seeder by hand, and the start adds basic data by itself (No issue).
- **Target.** The start changes no existing rows. The code does not do this yet: `src/Install/Seeder.php` sets the system of vests that have none when it first adds the system, `src/Arena/Tables/Services/TableGameLinkSync.php` rewrites and removes the links between tables and games, and `cache:clean -i` in the start scripts forgets the loaded game (No issue).

## Data migration at the cutover

- A person starts one prepared command during the cutover, after a backup. The installer and the scheduler never start it.
- Games are migrated by `php bin/console games:migrate`, which stores nothing without `--write` and never changes the legacy tables. It makes no backup itself.

## PHPStan

- **Target.** PHPStan runs at level 10 without a baseline ([tools.md](tools.md#versions)). The code does not do this yet: level 8 with `phpstan-baseline.neon` (No issue).

## Delivery

- **Target.** An arena gets the application as an image built and published by the pipeline ([ADR-0010](../adr/0010-the-image-holds-the-application.md)). The code does not do this yet: the images are built and tested, publication is switched off and the arenas still fetch the code with `start.sh` (No issue).

## Tests that need a database

The rule of [testing.md](testing.md#database-in-tests) applies: the default suite runs without a database, and a test that needs one uses a temporary SQLite file.

- **Target.** The code does not do this yet: the database-backed tests in `tests/Integration` need MariaDB and Redis, CI runs only `composer test`, and there is no SQLite support trait (No issue).
- Until then the integration tests MUST run regularly in CI, on MariaDB and Redis. They do not yet: run `composer test:integration` when a change touches what they cover.
- The way there, step by step and not in passing:
  1. Run the integration suite in CI as it is.
  2. Rules that are only reached through a full flow (mapping, calculations, decisions of the import) become unit tests.
  3. Give the tests a cache and session storage that needs no Redis; most of them need Redis only because the application is configured with it.
  4. Add the SQLite support trait to `tests/Support` and move the tests of repositories and services that use plain queries.
  5. What depends on MariaDB stays on MariaDB in the `db-engine` group, run on a schedule: the installer and its schema (the migrations are MariaDB DDL), `games:migrate`, and locking.
