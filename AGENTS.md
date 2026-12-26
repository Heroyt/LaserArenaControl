# LaserArenaControl Agent Guidelines

These instructions apply to the whole repository. Follow them before making changes in this project, regardless of the
agent or editor being used.

<!-- esoul-guidelines:begin agents -->
## Project guidelines

Before changing code, read [docs/project_guidelines/index.md](docs/project_guidelines/index.md) and the guidelines that cover what you touch. They take precedence over generic framework documentation and generated advice. This block is managed by `esoul-guidelines`; do not edit it, run `esoul-guidelines sync` (`vendor/bin/esoul-guidelines sync` where the package is a Composer dependency of the project) instead.

Rules for every task:

- [Testing](docs/project_guidelines/testing.md) - Which tests the project keeps and how many per risk tier, how error messages and authorization are tested, regression and test-writing rules, the cost of integration tests, the suite time budget, test groups, flaky tests and the testing workflow.
- [Security and data](docs/project_guidelines/security-and-data.md) - Secrets, personal and client data, real data and anonymized dumps, production access, authorization and its tests, sessions and accounts.
- [Workflow](docs/project_guidelines/workflow.md) - Tasking basics, branch naming, commit convention, repository rules, pull request rules and the path from issue to merge.
<!-- esoul-guidelines:end agents -->

## Project rules

The guidelines above apply. The rules below are LaserArenaControl's own and add to them; the longer ones are in
[docs/project_guidelines/project.md](docs/project_guidelines/project.md), the recorded exceptions in
[docs/adr/index.md](docs/adr/index.md) (a guideline marks each place they override). What
`project.md` marks as **Target** is not done yet; do not close it in passing.

## Project Shape

LaserArenaControl is a PHP application for LaserGame arena control, result import, game management, gates/screens,
printing, and LaserLiga integration. The images, CI and the composer platform (`config.platform.php`) are PHP 8.6; `composer.json` needs at least 8.5.

- Main app namespace: `App\`, mapped to `src/`.
- Optional feature areas live in `src/Arena/Tables` (`App\Arena\Tables\`) and `src/Competition` (`App\Competition\`); extension contracts are in `src/Core/Extensions`. There is no module loader: their services are in `config/di/configs/tables.neon` and `config/di/configs/competition.neon`, routes in `routes/arena` and `routes/competition`, templates in `templates/arena` and `templates/competition`, assets in `assets/*/tables` and `assets/*/tournament`.
- Runtime stack: RoadRunner, Nginx, MariaDB, Redis/KeyDB, Gotenberg, Prometheus/Grafana in Docker.
- Backend framework pieces: LSR packages, Nette DI, LSR routing, Dibi ORM/database access, Latte templates, Symfony
  Console/Serializer/Lock, `lsr/console` and `lsr/scheduler` (the scheduler runs as a RoadRunner `service`, see `.rr.yaml`).
- Frontend stack: the Latte pages use TypeScript, SCSS, Bootstrap 5, Font Awesome subsets and esbuild; the Vue pages use
  Vue 3 + Inertia, the eSoul design system (`assets/js/design-system`, `docs/design-system/`) and Vite; pnpm for both. See
  [Two frontends](docs/project_guidelines/project.md#two-frontends).

## Read First

Before changing behavior, inspect the relevant nearby files and config:

- Routes: `routes/00-health.php`, `routes/10-public.php`, `routes/20-web.php`, `routes/30-settings.php`, `routes/40-api.php`.
  Route files load in file-name order; the optional areas add theirs in `config/di/configs/tables.neon` and `config/di/configs/competition.neon`.
- Services and DI: `config/services.php` (load order), `config/di/` (`extensions/<package>.neon` one per package extension, `configs/*.neon` one per concern, `services*.neon`, `environment.php`, `constants.php`; see the README section Configuration).
- Console commands: `src/Cli/Commands/` and `bin/console`.
- Async/background work: `src/Cron/`, `src/Tasks/`, `src/CQRS/`.
- Reading or writing games: the switch to the unified game tables is in progress, see
  [docs/unified-games.md](docs/unified-games.md).
- Game model behavior: `src/GameModels/` is a nested Git checkout/submodule-like tree; treat it as a separate ownership
  area and avoid broad edits there unless required.
- Frontend entry/build: `assets/js/`, `assets/scss/`, `esbuild.mjs`, `package.json`.
- Templates: `templates/**/*.latte`.
- Translations: `languages/**/*.po`, `languages/**/*.pot`; compiled `.mo` files are generated artifacts unless the task
  explicitly asks for them.

## Coding Rules

- Keep public API route names, URL shapes, payload keys, and result file semantics backward compatible unless the task
  explicitly calls for a break.
- Use readonly DTOs/services and PHPDoc generics where they help PHPStan understand the code.
- This codebase has legacy and modern styles side by side; match the edited area.
- Be careful with hardware/control flows. Game loading, gates, vest sync, RTSP, and Windows `lmxControl/` scripts affect
  real arena operations.
- `private/`, `.env`, `logs/`, `temp/`, `upload/`, `lac/`, `lmx/`, `node_modules/`, `vendor/`, and `dist/` are
  local/generated and never committed.

## Validation

- Tests: `composer test` (unit suite, no database needed), or a specific test file such as `vendor/bin/phpunit tests/Unit/FairTeamsTest.php`. Database-backed tests live in `tests/Integration`: `composer test:db` (throwaway MariaDB and Redis in Docker; CI does not run them). The FUNSPACE prepared-game contract (`tests/Integration/PreparedGamesContractTest.php`) is one of them; its fixtures are in `tests/Fixtures/PreparedGames/README.md`. Coverage: `composer test:coverage`.
- Golden files (`tests/Golden/`): the parsed result, recalculated scores, skill, trophies and the LaserLiga payload of sanitised
  result files are compared with `*.golden.json`. If a change of results is intended, run `composer golden:update` and
  review the diff in the PR; add result files with `composer golden:add -- <file.game>` (never copy raw files). See
  `tests/Golden/README.md`.
- Static analysis: `composer phpstan`.
- Coding standard: `composer cs`; automatic PHP fixes: `composer cs:fix`.
- Guidelines: `vendor/bin/esoul-guidelines check`.
- Frontend build: `pnpm run build`.
- Frontend watch during active work: `pnpm run watch`.
- Docker dev stack: `docker compose -f docker-compose-dev.yml up`.

If dependencies are missing, do not rewrite lockfiles casually. Ask before running install/update commands that may
fetch from the network or change many dependency files.

## Project Skills

Repository-local skills live under `.agents/skills/`. Load the relevant `SKILL.md` when the task matches:

- `.agents/skills/lac-project/SKILL.md` for general app changes, setup, validation, routing, services, CQRS, console,
  Docker/RoadRunner, and module work.
- `.agents/skills/lac-db-migrations/SKILL.md` for DB schema changes, migration NEON files, indexes, foreign keys, and
  install/update behavior.
- `.agents/skills/lac-results-imports/SKILL.md` for result parsing/import, game persistence, result files, scan/import
  commands, precache, highlights, or LaserLiga result sync.
- `.agents/skills/lac-ui-assets/SKILL.md` for Latte templates, Bootstrap UI, SCSS, TypeScript, gate screens,
  public/results pages, and esbuild assets.
- `.agents/skills/lac-gates-screens/SKILL.md` for gate screens and their settings.

The `lac-*` skills are this repository's own. The others are installed by `esoul-skills` and recorded in
`skills-lock.json`; their licences are in `.agents/skills/THIRD-PARTY-NOTICES.md`.
