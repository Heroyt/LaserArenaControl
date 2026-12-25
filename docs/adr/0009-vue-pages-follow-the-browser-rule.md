---
status: accepted
date: 2026-12-25
deciders: eSoul
---

# Vue pages support the browsers of the guidelines: Chrome and iPad

## Context

[ADR-0002](0002-vue-pages-support-chrome-only.md) limited the Vue pages to Chrome. The staff use the new game page on iPads, where every browser is WebKit.

## Decision

The Vue pages support Chrome and iPad. Support is the rule of [frontend.md](../project_guidelines/frontend.md#browser-support): features that are Baseline Widely available, without a project exception. This supersedes ADR-0002.

## Consequences

- A Newly available feature needs a polyfill loaded through `polyfills.ts` (the app calls `loadPolyfills()` before it mounts), or is an enhancement whose absence loses nothing.
- Vite builds for `baseline-widely-available`.
- Controls work by touch: targets are large enough for a finger, and nothing works only on hover.
- The keyboard and axe tests run in Chromium and WebKit.

## Alternatives considered

- Keeping Chrome only and leaving iPads on the Latte pages: the page the staff use most would not move.

## Implementation status

Implementation status as of 2026-12-25: `vite.config.ts` (build target), `assets/js/app.ts` (`loadPolyfills()`), `playwright.a11y.lac.config.ts` (Chromium and WebKit), `assets/js/design-system/ui/AppTeamPicker` (tap to open the collapsed picker), `@media (pointer: coarse)` in the small controls. No Vue page is in use yet, so none has been tried on an iPad (No issue).
