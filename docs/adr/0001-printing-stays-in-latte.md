---
status: accepted
date: 2026-12-25
deciders: eSoul
---

# Printed results stay in Latte

## Context

The pages of the application move from Latte to Vue one by one. Printed results are not pages a person uses: they are HTML rendered from Latte templates and converted to PDF. Whether that pipeline is the right one is a separate question that is still to be explored.

## Decision

Printing stays in Latte templates. It does not move to Vue with the rest of the application.

This overrides [architecture.md](../project_guidelines/architecture.md#templates-and-frontend-shell) for printing only.

## Consequences

- Latte, the print styles and their assets stay after the last page has moved to Vue.
- A component of the Vue pages cannot be reused in a print template; a result shown on screen and on paper is kept in step by hand.

## Alternatives considered

- **Vue pages for printing as well:** the current conversion takes server-rendered HTML, so it would need a different pipeline. Not decided before that pipeline has been explored.

## Implementation status as of 2026-12-25

Implemented: printing uses the Latte templates in `templates/`. Gap: none; the exploration of the print pipeline may supersede this record (No issue).
