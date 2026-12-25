# Architecture Decision Records

An ADR records a decision. Its existence does not prove that the behaviour is implemented: when code and an ADR differ, the ADR stays the target contract and the difference is listed in its *Implementation status*.

- This index is the source of truth for statuses; update the table and the ADR frontmatter together.
- Numbers are never reused and records are never deleted. A superseded record keeps its file and changes its status.
- Name files `NNNN-english-slug.md`, write them in English, and keep the sections Context, Decision, Consequences, Alternatives considered and Implementation status.
- Statuses and when to write an ADR: [domain.md](../project_guidelines/domain.md#adr-status-authority) and [documentation.md](../project_guidelines/documentation.md#adr-or-guideline).

## Records

| # | Decision | Status | Date |
|---|---|---|---|
| [0001](0001-printing-stays-in-latte.md) | Printed results stay in Latte | accepted | 2026-12-25 |
| [0002](0002-vue-pages-support-chrome-only.md) | Vue pages support Chrome only | superseded by ADR-0009 | 2026-12-25 |
| [0003](0003-branches-stay-stable-staging-next-until-the-release.md) | `stable`, `staging` and `next` stay until the release | accepted | 2026-12-25 |
| [0004](0004-the-review-agent-reviews-and-agents-merge-into-next.md) | A review agent reviews, and agents merge into `next` | accepted | 2026-12-25 |
| [0005](0005-tasking-stays-light.md) | Tasking stays light: GitHub issues, and none is required | accepted | 2026-12-25 |
| [0006](0006-php-8-6.md) | PHP 8.6 | accepted | 2026-12-25 |
| [0007](0007-arenas-are-self-contained-installations.md) | An arena is a self-contained installation | accepted | 2026-12-25 |
| [0008](0008-the-database-keeps-local-time.md) | The database keeps local time (Europe/Prague) | accepted | 2026-12-25 |
| [0009](0009-vue-pages-follow-the-browser-rule.md) | Vue pages support Chrome and iPad, as the guidelines say | accepted | 2026-12-25 |
| [0010](0010-the-image-holds-the-application.md) | The image holds the application, and an arena updates by changing its image | accepted | 2026-12-25 |
