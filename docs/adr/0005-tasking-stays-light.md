---
status: accepted
date: 2026-12-25
deciders: eSoul
---

# Tasking stays light: GitHub issues, and none is required

## Context

The project has one owner who directs the work directly; agreed changes are planned outside this repository.

## Decision

Tasks are GitHub issues. A change does not need an issue or a Freelo task.

This overrides [workflow.md](../project_guidelines/workflow.md#tasking).

## Consequences

A pull request is often the only record of why a change was made, so its description says it. A branch without an issue is named `<prefix>/<english-kebab-case>`.

## Alternatives considered

- **An issue for every change, as the guidelines say:** more bookkeeping than one owner gets value from.

## Implementation status as of 2026-12-25

Practised. No gap.
