---
status: accepted
date: 2026-12-25
deciders: eSoul
---

# The database keeps local time (Europe/Prague)

## Context

The application and the result files of the game consoles work in local time, and the arenas are in one time zone.

## Decision

The application clock is `Europe/Prague` and the database holds local time, with summer time. A time exchanged with another system carries its offset.

This overrides the UTC rules of [domain.md](../project_guidelines/domain.md#time-and-dates) for the clock and for stored times; its other rules apply.

## Consequences

The hour repeated when summer time ends is ambiguous in the database. An arena in another time zone needs a new decision.

## Alternatives considered

- **UTC in the database, as the guidelines say:** every stored time would have to be converted, and the console files are local anyway.

## Implementation status as of 2026-12-25

`include/load.php`, `config/di/extensions/scheduler.neon`; the LaserLiga payload carries offsets (`tests/Golden/`). The other interfaces were not checked (No issue).
