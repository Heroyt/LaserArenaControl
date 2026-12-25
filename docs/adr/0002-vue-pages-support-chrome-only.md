---
status: superseded by ADR-0009
date: 2026-12-25
deciders: eSoul
---

# Vue pages support Chrome only

## Context

The guidelines of the design system require features that are Baseline Widely available, so that every major browser engine works. LaserArenaControl is operated by arena staff on machines the arena controls.

## Decision

The Vue pages support Chrome only. No work is done for Safari, WebKit or other engines.

This overrides [frontend.md](../project_guidelines/frontend.md#browser-support) for the choice of browsers.

## Consequences

- A feature is judged by its support in current Chrome, and no fallback or polyfill is written for another engine.
- Every browser on an iPad is WebKit, so the public page that runs on tablets stays on its old Latte version until a native application replaces it.
- A Vue page opened in another browser may not work.

## Alternatives considered

- **Baseline Widely available, as the guidelines say:** it costs testing and fallbacks for engines the arenas do not use for staff pages.

## Implementation status as of 2026-12-25

No Vue page is released yet.

Superseded by [ADR-0009](0009-vue-pages-follow-the-browser-rule.md): staff use the new game page on iPads.
