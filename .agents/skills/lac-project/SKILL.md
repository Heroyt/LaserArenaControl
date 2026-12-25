---
name: lac-project
description: Use for general development in LaserArenaControl, including PHP services, controllers, routes, CQRS
commands, console commands, modules, Docker/RoadRunner runtime, validation, and repository conventions.
---

# LaserArenaControl Project Workflow

## Start

1. Read `AGENTS.md`.
2. Inspect the nearest implementation, test, route, and config files before editing.
3. Check `git status --short` and preserve user changes.

## Main Map

- HTTP routes: `routes/00-health.php`, `routes/10-public.php`, `routes/20-web.php`, `routes/30-settings.php`, `routes/40-api.php`.
- Controllers: `src/Http/Controllers/`.
- Services: `src/Services/`.
- DI/config: `config/services.php`, `config/di/` (`extensions/`, `configs/`, `environment.php`).
- CQRS: `src/CQRS/Commands/`, `src/CQRS/CommandHandlers/`, `src/CQRS/Queries/`.
- Console: `src/Cli/Commands/`, entrypoint `bin/console`.
- Scheduled/background: `src/Cron/`, `src/Tasks/`, `config/di/extensions/scheduler.neon`, `config/di/configs/jobs.neon`.
- Feature areas: `src/Arena/Tables/`, `src/Competition/` (tournaments), extension contracts `src/Core/Extensions/`.
- Runtime: `.rr.yaml`, `config/di/extensions/roadrunner.neon`, `docker-compose-dev.yml`, `start.sh`; production images: `docker/README.md`.

## Implementation Rules

- Prefer existing LSR/Nette/Dibi patterns over new framework abstractions.
- Add services through existing DI config patterns when constructor injection is needed.
- Keep controller actions thin; put parsing, persistence, sync, and calculations into services or command handlers.
- Preserve route compatibility unless the task explicitly asks to change it.
- Treat `src/GameModels/` as a separate nested Git checkout/ownership area; avoid broad edits there.
- Keep generated/runtime files out of changes: `temp/`, `logs/`, `upload/`, `dist/`, `vendor/`, `node_modules/`, `lac/`,
  `lmx/`, `.env`, `private/config.ini`.

## Validation

Use the narrowest meaningful check:

```sh
vendor/bin/phpunit
composer phpstan
composer cs
pnpm run build
```

For full regression when behavior spans modules or import flows:

```sh
vendor/bin/phpunit
```

When Docker runtime behavior is relevant:

```sh
docker compose -f docker-compose-dev.yml up
```

Do not run dependency updates or Docker image publishing scripts unless explicitly requested.
