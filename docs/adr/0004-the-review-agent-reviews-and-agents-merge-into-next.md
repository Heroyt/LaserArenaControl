---
status: accepted
date: 2026-12-25
deciders: eSoul
---

# A review agent reviews, and agents merge into `next`

## Context

Much of the work on `next` is written by agents, faster than a person can review and merge it.

## Decision

For pull requests into `next`, the review of the review agent takes the place of the human review and approval, and the agent that wrote the change merges it once the checks pass. CodeRabbit reviews as before. Pull requests into `stable` are merged by the owner.

This overrides [code-review.md](../project_guidelines/code-review.md#who-reviews) and the reviewer and merge rules of [workflow.md](../project_guidelines/workflow.md#pull-requests); the other rules of that section apply.

## Consequences

Code reaches `next` without a person having read it; the release from `next` is where a person decides what arenas get.

## Alternatives considered

- **A human reviewer for every pull request:** the work would wait for that one person.

## Implementation status as of 2026-12-25

Practised on the pull requests into `next`.
