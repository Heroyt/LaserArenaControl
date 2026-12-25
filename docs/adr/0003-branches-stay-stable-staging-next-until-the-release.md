---
status: accepted
date: 2026-12-25
deciders: eSoul
---

# `stable`, `staging` and `next` stay until the release

## Context

Arenas take the application from `stable`, and `staging` is tried before it. The work on the next major version must not reach an arena before its release.

## Decision

Until the release the branches are `stable` (production, the default branch), `staging` (pre-release) and `next` (integration of the next version), as the README describes.

This overrides [workflow.md](../project_guidelines/workflow.md#branches).

## Consequences

Hotfixes go to `stable` and are merged forward. After the release the set is decided again; `master` and `staging` alone are likely, but not decided.

## Alternatives considered

- **One default branch now, as the guidelines say:** arenas would get unreleased work.

## Implementation status as of 2026-12-25

Implemented as described in the README. Gap: `next` has no branch ruleset (No issue).
