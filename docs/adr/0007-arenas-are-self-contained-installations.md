---
status: accepted
date: 2026-12-25
deciders: eSoul
---

# An arena is a self-contained installation

## Context

An arena runs the application on its own machine, away from eSoul's servers, and nobody there runs commands by hand.

## Decision

- Each arena runs its own MariaDB and its own Redis-compatible cache beside the application, not a shared database server.
- `bin/console install`, which runs at every start, also adds missing basic data.

This overrides [deployment.md](../project_guidelines/deployment.md#database) and [deployment.md](../project_guidelines/deployment.md#stack-runtime) for the database, and [deployment.md](../project_guidelines/deployment.md#the-production-start-entrypoint) for adding missing basic data at start.

It does not except [security-and-data.md](../project_guidelines/security-and-data.md#production-access): the production-data rules cannot be excepted, and nothing here allows changing what an arena already has.

## Consequences

Every installation is updated, backed up and repaired on its own. What the start adds must be safe to run again. The guidelines have no rule for software installed at a customer's site yet; that is an open gap, not something this record settles.

## Alternatives considered

- **A shared database server:** an arena would stop working without its connection.
- **A seeder run by hand after an update:** there is nobody to run it.

## Implementation status as of 2026-12-25

`docker-compose.arena.yml`, `docker/production/start.sh`, `src/Install/Seeder.php`. Gaps: the start also changes existing rows, see [project.md](../project_guidelines/project.md#data-at-every-start); the cache is still KeyDB, see [project.md](../project_guidelines/project.md#cache) (No issue).
