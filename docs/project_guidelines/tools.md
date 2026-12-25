<!-- esoul-guidelines:begin tools -->
# Project guidelines - Tools

This file lists the tools the project uses and how to run them.

## Versions

> **Project exception:** PHP 8.6, with code and tests valid on 8.4 until the production image and CI move; the other rows apply. ([ADR](../../docs/adr/0006-php-8-6.md))

| Area                 | Tool                                                                                             |
| -------------------- | ------------------------------------------------------------------------------------------------ |
| PHP                  | 8.5                                                                                              |
| Framework            | LSR packages (`lsr/*`) at the versions locked in `composer.lock`                                 |
| Runtime              | RoadRunner (`rr`), PSR-7 worker                                                                  |
| Static analysis      | PHPStan level 10 (`phpstan.neon`); the level MUST NOT be lowered                                 |
| Code style           | PHP-CS-Fixer (`.php-cs-fixer.php` is the PHP formatting contract)                                |
| PHP tests            | PHPUnit 13, paratest                                                                             |
| Node                 | 26                                                                                               |
| Package manager      | pnpm 12 (the latest release, `packageManager`)                                              |
| Frontend build       | Vite 8, Vue 3, Inertia 3, TypeScript                                                             |
| Frontend checks      | ESLint (flat config), Prettier (printWidth 150, tabWidth 4), `vue-tsc`, Vitest                   |

- `composer.json`, `composer.lock`, `package.json` and `pnpm-lock.yaml` are authoritative for installed versions.
- New LSR applications start at PHPStan level 10. An existing application below it raises the level when it can, fixing findings in code; a baseline is not a way to get there.
- Use API documentation and installed source that match the locked `lsr/*` versions and the PHPUnit major/minor, even when linked documentation is newer. Read the installed `vendor/lsr/*` source before concluding that a feature is unavailable.
- When chaining a method on a newly instantiated class, write `new Foo()->bar()`; only the constructor call's parentheses are needed.
- A project created from the template has no lock files until `composer install` and `pnpm install` have run once. Commit `composer.lock` and `pnpm-lock.yaml` before the first Docker build, which fails without them.

<!-- from: package/mutation-testing -->
Mutation testing adds this row:

| Area | Tool | Source |
|---|---|---|
| Mutation testing | Infection (local, optional) | `infection.json5` |

## Where tools run

- Run tools through the `composer` and `pnpm` scripts, never through globally installed binaries, so local runs and CI use the same versions and configuration.
- PHP tools run in the project's PHP container or a matching local PHP; prefix PHPUnit with `XDEBUG_MODE=off` unless you need the debugger or coverage.
- RoadRunner runs the application in development and production (`rr serve -c .rr.yaml`); the container start scripts prepare the runtime and start it ([deployment.md](deployment.md)).

## Tool caches

Tool caches live under `temp/tools/` (ignored with the rest of `temp/`):

| Tool         | Cache                              |
| ------------ | ---------------------------------- |
| PHPStan      | `temp/tools/phpstan`               |
| PHPUnit      | `temp/tools/phpunit`               |
| PHP-CS-Fixer | `temp/tools/php-cs-fixer.cache`    |

The rest of `temp/` is the application runtime cache (DI container, Latte, models, catalogs, sessions); do not clear one when you mean the other. Clear the generated DI container with `php bin/console container:clean` after changing DI configuration. `temp/queue/` is not cache: it holds the jobs queue file ([Background work](architecture.md#background-work)), and no cache clean removes it.

<!-- from: package/mutation-testing -->
On LSR, Infection's cache is `temp/tools/infection`, next to the other tool caches.

## Read-only verification

These commands do not rewrite tracked files.

### PHP

```bash
composer phpstan
composer cs
composer test
```

`composer test:parallel` runs the same suite with paratest.

### Frontend

```bash
pnpm eslint
pnpm format:check
pnpm tsc
pnpm test
pnpm build
```

### Guidelines

```bash
vendor/bin/esoul-guidelines check  # drift of the rendered guidelines, the AGENTS.md block and the lock; never writes
```

CI runs it as the stage `Guidelines check` of the shared pipeline, from the project's own `vendor/` (see [deployment.md](deployment.md#delivery-path)); a failure is fixed with `esoul-guidelines sync` after the content was moved out of the managed block, not by editing the block.

## Formatting and lint autofixes

Mutating commands are explicit developer actions: run them deliberately, inspect the diff, then rerun the read-only checks.

### PHP

```bash
composer cs:fix
```

`composer cs:fix` rewrites PHP files; `composer cs` is its read-only `--dry-run --diff` counterpart.

### Frontend

```bash
pnpm eslint:fix
pnpm format
```

`pnpm eslint:fix` (ESLint `--fix`) and `pnpm format` (Prettier `--write`) rewrite files. Formatting is required before committing: `composer cs:fix` for PHP and `pnpm format` for the frontend.

## Runtime commands

```bash
php ./bin/console list              # console entrypoint
php ./bin/console app:install       # apply database installation and migrations
php ./bin/console container:clean   # drop the generated DI container
pnpm dev                            # Vite dev server
pnpm build                          # production frontend build
```

`app:install --fresh` drops all tables; use it only on a disposable database ([architecture.md](architecture.md#migrations)).

## Documentation checks

When the repository ships a documentation launcher (it requires Docker for the build):

```bash
docs/documentation validate
docs/documentation build
```

## Known pitfalls

<!-- from: package/mariadb -->
- On MariaDB and MySQL a `timestamp()` column without `nullable()` or a default fails under strict mode (error 1067), and `ONLY_FULL_GROUP_BY` rejects a `SELECT` expression that differs from the `GROUP BY` one. Both pass on SQLite.

## Mutation testing (local, optional)

<!-- from: package/mutation-testing -->
```bash
composer mutation
```

`composer mutation` runs Infection on your machine before you push. It is optional, never a CI gate and sets no score threshold. How to read the output and handle escaped mutants is described in the mutation testing section of [testing.md](testing.md#mutation-testing).

## Design system

<!-- from: package/design-system -->
The kit is code in the project's repository, copied from the `design-system` template addon: there is no package, no registry and no token for it. The Versions tables of the framework and package layers name no styling system; this section is the one for the design system.

### Dependencies

- `reka-ui`, `@floating-ui/dom` and the polyfill packages are ordinary dependencies of the project, and so are Storybook, Playwright, `@axe-core/playwright` and `stylelint-declaration-strict-value` (the last three, and Storybook, as dev dependencies). They follow the project's normal dependency rules (the pnpm settings, the release-age rule, the update routine); the design system needs no scope line in `.npmrc`, no token and no exception in `pnpm-workspace.yaml`, in CI or in an image build.
- A project component MAY build on `reka-ui` ([Project interactive components](frontend.md#project-interactive-components)).

### Commands

```bash
pnpm storybook         # Storybook dev server: the stories of the kit and of the project's own components that have them, with the project's tokens
pnpm storybook:build   # static Storybook build into storybook-static/ (read-only: writes only the ignored output)
pnpm stylelint         # stylelint with the project's configuration (read-only)
pnpm test:a11y         # Playwright keyboard and axe specs of the widgets (playwright.a11y.config.ts) against storybook-static; local only
```

- `pnpm stylelint` is read-only and runs with the other checks of the stack. `pnpm storybook:build` runs before a pull request that adds or changes a component, a variant or a token, because the specs of [testing.md](testing.md#design-system-tests) run against its output.
- **`pnpm test:a11y` runs on a developer's machine only.** No Jenkinsfile, CI step or image build references it; the pull request that changes a widget's behaviour records the result.
- `pnpm stylelint --fix` is an autofix, a developer action like `eslint:fix` and `format`: review the diff, then rerun the read-only command.
- An agent runs `pnpm storybook` in the background and stops it when done, like the dev server.

### Storybook

- Configuration is in `.storybook/main.ts` and `.storybook/preview.ts`; `preview.ts` imports the project's global CSS entry ([CSS architecture](frontend.md#css-architecture)), so every story renders with the project's tokens and layers.
- `main.ts` loads the stories beside every component (`<Name>.vue.stories.ts`, and `<Name>.astro.stories.ts` for an Astro component, which uses `@storybook-astro/framework`; the two forms of a component have distinct titles). Storybook is the catalogue of the project's design system; stories of the project's own components are opt-in ([Design system](frontend.md#design-system)).
- Storybook is a development tool: a dev dependency, never part of the production build or image, and not published as a site.

### Stylelint

- `stylelint.config.mjs` is the project's own file at the root, copied from the template; it extends the preset `lint/stylelint-preset.mjs` of the design-system folder, which uses `stylelint-declaration-strict-value`, and lists the file that declares the custom properties in `referenceFiles`: `tokens.css`. Without it the rule against unknown custom properties cannot tell a token from a typo. The preset also has the rule `design-system/component-scope`: every selector of a `ui/**/<Name>.css` contains the component's root class `.app-<kebab-name>` ([CSS architecture](frontend.md#css-architecture)).
- It enforces strict values, no hex colours, no `!important`, no ids, no unknown custom properties and a description on every disable. A disable is the exception of [Design-system exceptions](frontend.md#design-system-exceptions); the configuration is not loosened per project.
- It covers the project's stylesheets, component CSS included.

### ESLint

- The design-system folder holds `lint/eslint-plugin.mjs` and `lint/eslint-config.mjs` (Astro: `src/components/ui/lint/`), wired through the slots of the project's `eslint.config.js`. Its rules are prefixed `design-system/`: `no-engine-imports` bans `reka-ui`, `@floating-ui/*` and the polyfill packages outside the design-system folder (an own component inside it may use `reka-ui`), `no-deep-imports` allows outside it only the entry, `polyfills.ts` and the island entry, and `no-inline-style` and `no-style-binding` ban inline styles and `:style` outside it, while `no-style-block` reports a `<style>` block outside it as a warning, not an error (scoped styles in a page are discouraged, not forbidden), and inside it as an error (a component's CSS is its `<Name>.css`); inside the design system (`components/ui/`, `design-system/`) a `style` attribute MAY set custom properties only, for per-instance values, and elsewhere `no-inline-style` forbids any `style` attribute.
- A project does not widen the rules; a deviation is the exception of [Design-system exceptions](frontend.md#design-system-exceptions).

### Updates from the template

- A fix or a new component of the template reaches the project as a template changelog entry. `esoul-project-update` applies the entries since the commit recorded in `.esoul/template.json` with a 3-way merge, one commit each, in one pull request; the project's edits of the copied files are the merge's "ours" side.
- The project MAY decline an entry with a reason. A conflict is resolved in favour of the recorded deviation in `docs/design-system/components.md`, or the deviation is dropped there in the same pull request.
- After an update: `pnpm stylelint`, `pnpm storybook:build`, a look at the stories of the changed components, and `pnpm test:a11y` locally when a widget changed ([testing.md](testing.md#design-system-tests)).

### Committed and generated files

| Path | Kind |
|---|---|
| `<js-root>/design-system/` (Astro: `src/components/ui/`) | committed: the entry, `polyfills.ts` and one directory per component (component, CSS, story, widget spec); the project edits it |
| `<css-root>/design-system/` (`layers.css`) | committed: the foundation, copied from the template |
| `tokens.css` and the CSS entries (the global one and any section entry) | committed; `tokens.css` is copied with neutral values and edited in place to the design ([Design tokens](frontend.md#design-tokens)) |
| `.storybook/`, `stylelint.config.mjs`, the lint folder of the design system (`lint/`), `playwright.a11y.config.ts` | committed |
| `docs/design-system/tokens.md`, `docs/design-system/components.md` | committed, updated with every token and component change and every deviation from the template |
| `.esoul/template.json` | committed, written by `esoul-project-update`; never edited by hand |
| `storybook-static/`, `playwright-report/`, `test-results/` | output: ignored, never edited and never committed |

- Nothing is generated from the design: there is no export or sync step, and no committed file claims to be one.

> Local additions go below this managed block. Content outside the block is preserved when the guidelines are synced.
<!-- esoul-guidelines:end tools -->
