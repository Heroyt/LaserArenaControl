# Design system

This project takes the eSoul design system: a page writes its own HTML with the layout classes and the utilities, it uses the components for what is reusable, and the components read only tokens. The `design-system` addon of the eSoul app
templates (`.esoul/template.json` lists it) wired it in. The rules are in the project guidelines (`docs/project_guidelines/`: `tools.md` › Design system, `frontend.md` › Pages and components, `testing.md`); this file is the how-to.

- **The components are the project's code.** The addon copied them into the project: the foundation CSS, the components with their CSS, stories and tests, the polyfill loader and the lint. There is no package to install or to wait for:
  edit a component where the design needs it, like any other file of the project. `reka-ui` (and `@floating-ui/dom`, the polyfill packages) are ordinary dependencies; an own component may be built on them (see [Components of the project](#components-of-the-project)).
- **Later fixes and new components** arrive as entries of the template's changelog; the `esoul-project-update` skill applies them with a three-way merge against the commit in `.esoul/template.json`, so a component the project changed keeps its change.
  A project may decline an entry with a reason. A general improvement of a component goes back to `app-templates` as a pull request (see [Changing a component](#changing-a-component)).
- This project owns its tokens (`tokens.css`), the copied components, its own components and the stories of those.
- **The copied files are formatted like any other file.** The project's Prettier (its `prettier.config.mjs` or `.prettierrc`, the scripts `format` and `format:check`) covers them: no ignore entry and no override exists for them. Run `pnpm run format` after an edit; the formatting of the project is the project's concern.

## What the addon gives a project

The template of a new project has this addon as its default: `.esoul/template.json` lists it, and nothing else styles the application (no Tailwind, no shadcn-vue). A project that began on the earlier
Tailwind baseline has the addon `tailwind-shadcn` instead; the two exclude each other, and [Migration](#migration-from-tailwind-shadcn) moves a project from one to the other.

| What                                                               | Laravel (Inertia, Vue)                                    | LSR                                                    | Astro                                                       |
| ------------------------------------------------------------------ | --------------------------------------------------------- | ------------------------------------------------------ | ----------------------------------------------------------- |
| Token file                                                         | `resources/css/tokens.css`                                | `assets/css/tokens.css`                                | `src/styles/tokens.css`                                     |
| CSS entry                                                          | `resources/css/app.css`                                   | `assets/css/app.css`                                   | `src/styles/global.css`                                     |
| Foundation CSS (layers, reset, base, layout primitives, utilities) | `resources/css/design-system/` (`layers.css`, ...)        | `assets/css/design-system/`                            | `src/styles/design-system/`                                 |
| Design-system entry                                                | `@/design-system` (`resources/js/design-system/index.ts`) | `@/design-system` (`assets/js/design-system/index.ts`) | `src/components/ui/index.ts` (and `vue.ts` for Vue islands) |
| Vue components                                                     | `resources/js/design-system/ui/<Name>/`                   | `assets/js/design-system/ui/<Name>/`                   | `src/components/ui/<Name>/` (the islands)                   |
| Astro components                                                   |                                                           |                                                        | `src/components/ui/<Name>/`                                 |
| Polyfill loader                                                    | `resources/js/design-system/polyfills.ts`                 | `assets/js/design-system/polyfills.ts`                 | `src/components/ui/polyfills.ts`                            |
| Lint (ESLint plugin and config, stylelint preset, their tests)     | `resources/js/design-system/lint/`                        | `assets/js/design-system/lint/`                        | `src/components/ui/lint/`                                   |

**One folder per component.** Everything of a component lives in `ui/<Name>/`: `<Name>.vue` and/or `<Name>.astro`, its CSS `<Name>.css` (the component imports it), the stories and, for a widget (`AppAlert`, `AppCheckbox`, `AppDialog`, `AppMenu`, `AppTextField`), `<Name>.a11y.spec.ts`.
In Astro the Vue form (an island) is in the folder of the Astro form: `ui/<Name>/<Name>.astro` and `ui/<Name>/<Name>.vue` side by side, and the components that have both forms (`AppAlert`, `AppButton`, `AppCard`, `AppLink`) share the one `<Name>.css` that both import. The stories are named after the component file, so that the two forms do not collide: `<Name>.astro.stories.ts` and `<Name>.vue.stories.ts` (their Storybook titles differ: `Astro/<Name>` and `Components/<Name>`). The `Layout` stories of the layout classes are in `ui/Layout/`.
The layout primitives are classes, not components (`app-stack`, `app-cluster`, `app-grid`, `app-sidebar`, `app-center`): their CSS is in the foundation `layout.css` (see [Pages, layout classes and utilities](#pages-layout-classes-and-utilities)).

**A component's CSS is a file of its own, scoped by name.** `<Name>.css` is global CSS, written like `AppButton.css`: the layer statement of `layers.css` first (`@layer reset, tokens, base, layout, components, utilities;`), everything inside `@layer components { ... }`, and every selector rooted at the component's class `.app-<kebab-name>`: its `__parts` (`.app-card__title`) and states as `data-*` or ARIA attributes (`.app-button[data-variant='ghost']`, `.app-button:is(:disabled, [aria-disabled='true'])`). Nothing leaks, because no other class is styled, so there is no `<style>` block (Astro or Vue) and no `:global()` in a component. Keyframes are named after the component (`@keyframes app-dialog-in`). The stylelint rule `design-system/component-scope` (`lint/stylelint-plugin.mjs`, switched on for `**/ui/*/*.css` by the preset) takes the root class from the file name (`AppTextField.css` is `.app-text-field`; a file whose name is not PascalCase is left alone) and checks that:

- every selector of a rule, each part of a comma list, has a class of its own compound that is the root class or one of its `__parts` or `--modifiers` (`.app-card`, `.app-card__title`, `.app-card--wide`; `.app-card-grid` and a root class only inside `:not()` or `:is()` do not count);
- there is no `:global()` anywhere in a selector;
- the name of a `@keyframes` starts with the root class (`app-dialog-in`).

A rule nested in another rule is relative to it and is not checked on its own; rules inside `@keyframes`, `@font-face` and `@property` are left out.

**Overriding another component needs one more class.** Rules of two stylesheets that have the same specificity are decided by the order the bundler writes them in, and the order of the production CSS is not stable (it follows the chunks a page loads). A rule of a component that overrides a class of another component (`.app-ticket-fan__intro .app-section-heading`) is therefore written with one class more than the rule it overrides (`.app-ticket-fan .app-ticket-fan__intro .app-section-heading`, against the heading's own `.app-section-heading[data-align]`), so that it wins whichever stylesheet comes last. The scoped attributes of a `<style scoped>` block used to add that weight; without them it is written out. A comment names the rule it out-ranks.

What it adds:

- the dependencies the components are built on, `reka-ui`, `@floating-ui/dom`, `@oddbird/popover-polyfill` and `invokers-polyfill`, and as dev dependencies Storybook, `stylelint`, `postcss-html`, `stylelint-declaration-strict-value`, `vue-eslint-parser`, `@playwright/test` and `@axe-core/playwright`; the Astro variants also get `@astrojs/vue` and `vue`, because the Vue components (the form fields) render as islands (`astro-static` registers the integration in `astro.config.mjs`);
- the scripts `stylelint`, `storybook`, `storybook:build` and `test:a11y`;
- `.storybook/` (`main.ts`, `preview.ts`; the Laravel and LSR variants also have `vite.config.ts`, a Vite config of its own for Storybook), which loads every `*.stories.ts` of the project and runs the polyfill loader. In the Astro variants `main.ts` also widens the framework's HTML sanitizer for the markup of stories (it passes slots and decorator strings through `sanitize-html`, whose defaults drop `data-*`, `button`, `section` and `svg`: the list in `main.ts` repeats the framework's own entries and adds those, with no `style`), and `preview.ts` loads the site's fonts (see [Fonts in Storybook](#fonts-in-storybook)). `ui/storyLayouts.ts` has `inColumns('1 2 3')`, a decorator that shows an Astro story as one cell of an `app-grid`, not as wide as the canvas (the card stories use it);
- `stylelint.config.mjs` (the preset in `lint/stylelint-preset.mjs`; the project's `tokens.css` is its reference file, so a `var(--x)` without a definition is an error);
- the CSS entry (the layers, then `tokens.css`; nothing else, see [CSS](#css)) and the token file `tokens.css`, which holds a neutral value for every token the components read: **placeholders until the design is read**;
- the sample files, written with the components, the layout classes and semantic elements: the Welcome page and `AppLayout` (the Inertia variants without the sign-in), the sign-in pages, layouts and account menu of `laravel-inertia`, the Home page of LSR, the layout, the 404 page and the home page of the Astro sites and the header, blocks, mobile menu and page of the CMS frontend. A small own component, `AppSkipLink`, is a place with its CSS in `AppSkipLink.css`;
- the project's ESLint rules in `eslint.config.js` (the slots `eslint-imports` and `eslint-configs`), the rule prefix is `design-system/`;
- `storybook-static/`, `playwright-report/` and `test-results/` in `.gitignore` and the guideline layer `package/design-system` in `esoul-guidelines.json` (run `esoul-guidelines sync`).

A Filament panel is a separate UI with its own Tailwind build of its theme (`resources/css/filament/*/theme.css`): in `laravel-inertia-filament` the Vite config loads the Tailwind plugin only for it, and the application's CSS stays the design system's.

## Pages, layout classes and utilities

A page (and an application component) is not bound to the component model: it writes its own HTML and uses the classes the design system offers, the layout primitives and the utilities. It sets no inline `style` and uses tokens only.

**Layout primitives** are classes of `layout.css`, written straight into markup; their variations are `data-*` attributes:

| Class         | What it does                                                                      | Attributes                                                                                                                       |
| ------------- | --------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------- |
| `app-stack`   | children in a column with one gap                                                 | `data-gap`, `data-align` (`start`, `center`, `end`, `stretch`)                                                                   |
| `app-cluster` | children in a row that wraps                                                      | `data-gap`, `data-align` (`start`, `end`, `baseline`), `data-justify` (`center`, `end`, `between`)                               |
| `app-grid`    | children in columns of equal width                                                | `data-gap`, `data-min` (`s`, `m`, `l`: the narrowest a column gets), `data-fill="fit"`, or `data-columns` (fixed columns, below) |
| `app-sidebar` | a side column (`app-sidebar__side`) and a content column (`app-sidebar__content`) | `data-gap`; the side column comes first or last in the markup, as it should appear                                               |
| `app-center`  | a centred column with a gutter                                                    | `data-width` (`narrow`, `wide`), `data-text="center"`                                                                            |

`data-gap` is a step of the space scale, `3xs` to `3xl`, or `none`; the default is `m` (`s` for a cluster). `app-grid` has as many columns as fit at its minimum width; `data-columns="1 2 3"` sets them: one column, two from the medium breakpoint (48rem) and three from the large one (64rem). One to three numbers from 1 to 6; a missing number keeps the one before it (`data-columns="2 4"`).
Any element carries the class: `<ul class="app-grid" data-columns="2 4">`, `<main class="app-center" data-width="narrow">`, `<figure class="app-stack" data-gap="xs">`.

**`data-*` or a utility class.** A `data-*` attribute styles a variant or a state of the thing it sits on, a component or a layout primitive (`data-variant`, `data-size`, `data-gap`, `data-columns`): each rule spells out its variation and is coupled to that thing.
Styling that applies to any element (visually hidden, no wrap, balanced text, alignment, ...) is a **utility class**, a modifier written once in `utilities.css`.

**Utilities are an open list this project owns.** `utilities.css` starts with `.visually-hidden`, `.text-balance` and `.text-nowrap`; add one when a general rule is needed in several places. A utility uses tokens only, is small and single-purpose, and is named for what it does. It is not a second Tailwind: there is no utility per spacing or colour value.

**A style block in a page is discouraged.** A page or application component that needs a rule of its own is a sign that the rule belongs in a component, a layout primitive or a utility. The lint reports a `<style>` block outside the design system as a warning (`design-system/no-style-block`), not an error. Inside the design system the same rule is an error: a component's CSS is `<Name>.css` next to it.

**When something becomes a component.** A component exists when it has behaviour, CSS of its own, or when pages reuse the same structure for different content: then it is a light reusable component, even without styles or behaviour of its own, and it composes classes and other components. A structure used once stays in the page's HTML.

## Components of the project

`docs/design-system/components.md` maps the design's components to the code and says, per component, whether it is `template` (the copy as the addon shipped it), `edited` (changed, with the reason in the Deviations table) or `own` (the project's own component).

A project may define any component the design needs, up to a fully interactive one with its own keyboard control, focus management and ARIA. The order of choice is the guideline's (`frontend.md` › Design system; the rules for an interactive component are in `frontend.md` › Project interactive components):
a native element first, then the template's components composed, and only when neither fits a component of its own that follows the WAI-ARIA Authoring Practices pattern of its widget: the keyboard map, focus management and its return,
roles, states and properties, the accessible name, a visible focus, disabled and invalid states, reduced motion and no state told by colour alone. An own component lives in the design-system folder and may be built on `reka-ui`; nothing outside that folder imports `reka-ui`,
`@floating-ui/*` or a polyfill package (`design-system/no-engine-imports` fails the lint), and a page imports the entry point only, not a component's file (`design-system/no-deep-imports`).

**Widgets of the project.** A widget the design needs and the template does not have (a carousel, a mega menu, a cookie banner, ...) is an own component inside the design system, in the component folder of the table above (`ui/<Name>/` next to the entry point; Astro: `src/components/ui/<Name>/`, an Astro and a Vue form in the same folder), with its CSS in `<Name>.css` next to the component (as `AppButton.css`: the layer statement, `@layer components { ... }`, every selector rooted at `.app-<kebab-name>`, no `<style>` block and no `:global()`), and, when it is interactive, its a11y spec; list it in the entry point (`index.ts`, and `vue.ts` for a Vue island). An own component is a folder with `<Name>.astro` and/or `<Name>.vue` and `<Name>.css`. **Its stories are optional** (`<Name>.astro.stories.ts`, `<Name>.vue.stories.ts`): the agent asks the user once whether the project's own components get stories and records the answer in `components.md`; the template's components keep theirs. An interactive widget keeps its `<Name>.a11y.spec.ts`, and that spec drives stories (`openStory(page, 'components-appcarousel--default')` opens one story of the built Storybook, and `ui/a11y-harness.ts` has no other way to render a component), so a widget with a spec has the stories the spec opens, whatever the answer is; `ui/stories.a11y.spec.ts` scans the stories there are, so a project without stories of its own components gets no axe scan of them from it.
**Nesting is allowed and encouraged:** a design-system component composes other design-system components, the template's and the project's own (an `AppCarousel` renders `AppButton` for its controls and `AppCard` for its slides). It imports a sibling component from the sibling's folder (`../AppButton/AppButton.vue`),
and the two lint rules above apply to files outside the design-system folder only, so they never stand in the way.

Variants are as in the template's components: the class names the component (`.app-button`), and `data-*` attributes name its variants and states (`data-variant="primary"`, `data-state="open"`). A component arranges its own parts with the layout classes (`app-stack`, `app-cluster`) as a page does.

**Tests** (`testing.md` › Design-system tests). A widget has `<Name>.a11y.spec.ts`: Playwright keyboard tests of its APG pattern and axe scans, in light and dark, in Chromium, Firefox and WebKit. An own component with interactive behaviour gets the same, next to it, using `ui/a11y-harness.ts`.
They run **locally, never in CI** (the CI runs `pnpm run stylelint` and `pnpm run storybook:build` where the scripts exist: `templateVariantChecks` for the template's variants, `laravelPipeline`, `lsrPipeline` and `astroPipeline` for a project; a project opts out with `designSystem: false` for Laravel and LSR, or `checks: [stylelint: false, storybook: false]` for Astro): `pnpm run storybook:build`, then `pnpm run test:a11y` (the browsers once: `pnpm exec playwright install chromium firefox webkit`); run them before the pull request is opened and write the result into the PR notes.
`ui/stories.a11y.spec.ts` scans every story, one test per story read from `storybook-static/index.json` (a failure names the story, and the stories spread over the workers), so a new story is checked without a new test. `openStory` in the harness waits for the story's element and, in the Astro variants, for the framework's "Rendering story..." line to go before axe scans; a test has 90 s (the Firefox scan of a component with many states takes 20 to 35 s while nine workers share the machine). Stories are the catalogue, not tests, and the 390 and 1440 px screenshots of [Review material](#review-material) are a local step and material for the review, not tests.
The polyfill loader's date test (`polyfills.test.ts`) and the lint tests (`lint/*.test.ts`) are ordinary unit tests of `pnpm test`: the first fails once an entry of the loader is past the date it carries; delete that entry, the browsers have the feature.

**Polyfills.** `polyfills.ts` feature-detects popover, invoker commands, anchor positioning and `<dialog closedby>` and loads a polyfill only where the browser lacks the feature; each entry carries `removeAfter`, the date it goes away.
Call `loadPolyfills()` once, early, in the application's entry. No page or component imports a polyfill package itself.

**Scroll lock.** A modal `<dialog>` locks the scroll of the page through `html[data-scroll-lock]` (`base.css`), which script sets: `AppDialog` does it itself (`ui/scrollLock.ts`, in the folder of the components). A native `<dialog>` that is not an `AppDialog` calls `watchScrollLock()` once, early, next to `loadPolyfills()`. Where the page shows a classic scrollbar (one that takes width, as on Windows), the attribute's value is `gutter` and the lock keeps the scrollbar's place, so the page does not shift sideways. State of the root is an attribute that script sets, never a `:has()` anchored at `html`, `body` or `:root`: the browser re-evaluates such a selector after every change of the DOM, and the stylelint preset refuses it.

## Changing a component

- **Edit freely.** A component is the project's file. Change it where the design needs it; keep to the rules of the guideline (tokens only, `data-*` variants, the keyboard pattern of a widget) and run its stories and `pnpm run test:a11y` for a widget.
- **Record a deliberate change** in `components.md` (Status `edited`, a row in the Deviations table with the reason and, for a visual deviation from the design, the client's approval). The record is what tells a later update why the copy differs.
- **Template updates.** A fix or a new component from the template arrives as a changelog entry; `esoul-project-update` merges it against the copy the project began from. A conflict in a file the project edited is resolved by a person; the project may decline the entry with a reason.
- **A general improvement** (a bug, a missing variant, a new widget every project can use) is also made in `app-templates`, as a pull request to the `design-system` addon, so the next project and the next update get it. Keep it free of the project's tokens and wording.

## CSS

Two kinds of CSS, loaded in different ways:

- **The global entry** (the table above has its path) holds what every page needs, in this order: `design-system/layers.css` (the layer order `@layer reset, tokens, base, layout, components, utilities;`, then the reset (the browsers' differences, and no border, background or padding on a `button`, no markers or padding on a `ul` or `ol` that has a class: a component does not repeat them), the base styles, the layout primitives and the utilities: the open list `.visually-hidden`, `.text-balance` and `.text-nowrap` that the project owns, which components and pages use),
  then this project's `tokens.css`. The first `@layer` statement fixes the order for every chunk that comes after it, so the entry is loaded before any component CSS. Nothing else belongs in it except what the design needs (fonts).
- **Component CSS** is not in the entry. Each component's CSS is `<Name>.css` beside the component and the component imports it (`import './AppButton.css';` in the Astro frontmatter or the Vue `<script setup>`), so the bundler (Vite in Laravel and LSR, Astro per page) loads a component's CSS only on the pages where the component is used; Inertia's lazy pages load it with the page. In Laravel and LSR the components a page uses are grouped into a few larger modules, not one file each (the rule below).
  An own component's `<Name>.css` is split by the bundler the same way. Import nothing of it yourself, and write no `@import` of a component's CSS into the entry. Markup written by hand with a component's class (`class="app-button"`) without the component gets no style: use the component. The layout classes and the utilities are in the global entry and need no component.
  Every component stylesheet starts with the same layer statement as `layers.css`, so the order holds whichever chunk the bundler loads first; never change it in one file only. In Astro a page with a Vue island loads only the CSS of the components the island uses, because `vue.ts` re-exports each Vue component from its own file. In Astro a page loads only the CSS of the components it renders although it imports them from the entry point: the Vite plugin `design-system:barrel` (`src/integrations/designSystem.mjs`, in `vite.plugins` of `astro.config.mjs`) rewrites `import { AppButton } from '@/components/ui'` in the compiled modules into an import of `AppButton.astro`, because Astro gives a page the CSS of every module its imports reach and the entry point reaches all of them (marking the files side-effect free, as the Vue variants do, does not help: Astro reads the import graph before the bundler drops anything). The plugin `design-system:layer-order` adds the layer statement to any CSS that opens a layer without stating it (the component files state it themselves). The small component stylesheets (under Astro's 4 KB `assetsInlineLimit`) are inlined into the page, so a page links one to three CSS files: leave that limit at its default for `.css`.
  **Modules of the components (Laravel and LSR).** A file per component costs a request per component, so `vite.config.ts` groups the components under `design-system/ui/` by what pages use (the plugin `design-system:chunks`, Vite's `build.rolldownOptions.output.codeSplitting.groups`). A group is one JS and one CSS file, loaded after the global entry's CSS, and holds only the components some page imports:

    | Module                 | Holds                                                                                                                                                                                      | Loaded by                               |
    | ---------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | --------------------------------------- |
    | `design-system`        | every component under `ui/` except the next group: what the guest and public pages share (`AppButton`, `AppTextField`, `AppCard`, ...) and what the authenticated shell adds (`AppDialog`) | every page that uses a component        |
    | `design-system-engine` | `AppMenu` and the engine it stands on (`reka-ui`, `@floating-ui/*` and the libraries `reka-ui` brings)                                                                                     | the pages whose layout renders the menu |

    So a guest page loads the global entry's CSS and `design-system.css` (two stylesheets) and never the engine; a page with the menu adds `design-system-engine.css`. A component of the group that a page does not use is still loaded with the group, when another page uses it: the price of the larger module. A page's own `<style>` block still goes into the page's chunk.
    **Tuning the groups.** The groups are a starting point for a project with a handful of pages. As the pages grow, change them in `vite.config.ts`, and check the result in Vite's manifest, `.vite/manifest.json` in the `build.outDir` of `vite.config.ts` (`public/build/manifest.json` with the Laravel plugin, `build/.vite/manifest.json` in an LSR project that kept the template's `outDir`), where each page lists the CSS and JS files it loads: an own widget built on `reka-ui` joins the engine group (add its folder to that group's `test`), a heavy widget that only some pages use (a carousel, a chart, an editor) gets a group of its own with a higher `priority` than `design-system` and its folder in its `test`, and a module that no page loads together with the others is split off the same way. Keep a guest page at two stylesheets and without `reka-ui`; do not collapse everything into one bundle, because the guest page would load the menu engine.

A section with its own page shell (an area with a login-only or admin layout) **may** have an entry of its own. It starts with the same two imports, so the layer order and the tokens are the same, then adds only what the section needs:

```css
/* resources/css/auth.css */
@import './design-system/layers.css';
@import './tokens.css';
```

Laravel with Inertia: a second Vite entry and a root view of its own, used for the section's pages (`Inertia::setRootView('auth')` in the section's middleware). A visitor of the sign-in then loads `auth.css` and only the CSS of the components the sign-in uses:

```ts
// resources/js/auth.ts: the same createInertiaApp(...) as app.ts, with this import instead of '../css/app.css'
import '../css/auth.css';
```

```ts
// vite.config.ts
laravel({ input: ['resources/js/app.ts', 'resources/js/auth.ts', ...filamentThemes], refresh: true }),
```

```blade
{{-- resources/views/auth.blade.php: the view of app.blade.php with this line --}}
@vite(['resources/js/auth.ts', "resources/js/pages/{$page['component']}.vue"])
```

Astro: the layout of the section imports the section's entry instead of `global.css`, so the pages that use that layout load the section's entry and no other:

```astro
---
// src/layouts/AuthLayout.astro (the layout of the section, instead of BaseLayout.astro's import of global.css)
import '../styles/auth.css';
---
```

Rules for a section entry: it never reorders or redeclares the layers; it imports the project's one `tokens.css` (a section does not fork the tokens; a different look is a theme inside `tokens.css`); and Storybook loads the global entry (`.storybook/preview.ts`).
Add a section entry only when the section's pages load measurably less with it; a project with one page shell needs only the global entry.

## Migration from tailwind-shadcn

A project that has the addon `tailwind-shadcn` (the earlier baseline: Tailwind 4, shadcn-vue, `components.json`, `cn()`) moves to the design system in one branch, with the person who reviews it, or lets the `esoul-design-system` skill
carry it out. **`addon:apply design-system` refuses a project that records `tailwind-shadcn`**, so the order is: migrate, take `tailwind-shadcn` out of the record, then apply.
The sources to copy from are the layers `layers/addons/design-system/*` of `eSoul-cz/app-templates` (the sample, sign-in and layout files written on the design system); the components are copied by step 8.

1. **Prepare.** A Laravel project created before the addon also needs `esbuild: true` under `allowBuilds` in `pnpm-workspace.yaml` (Storybook bundles with it), or the install stops with `ERR_PNPM_IGNORED_BUILDS`.
   An Astro project needs `astro` 7.4.9 or later (7.3.9 or later on the 7.3 line) for the Vue integration: with an older one `pnpm run build` fails on `virtual:astro:app-entrypoint/@astrojs/vue`; `pnpm update astro` fixes it.
2. **Remove what the design system replaces.** The lines of `tailwind-shadcn` are wrapped in `@esoul-addon tailwind-shadcn` markers; delete each block with its markers, and the slot line after it can stay.
    - Packages: `tailwindcss`, `@tailwindcss/vite`, `tw-animate-css`, `tailwind-merge`, `clsx`, `class-variance-authority`, `prettier-plugin-tailwindcss`, `shadcn-vue` and `@lucide/vue`. Keep `reka-ui`: the components are built on it. Keep `tailwindcss` and `@tailwindcss/vite` in a project with a Filament panel: its theme build needs them.
    - `components.json`, the `cn()` helper (`utils/classes.ts` and its test), the generated primitives `design-system/ui/` and the lines that mention them: the markers block in `.prettierignore` (the line `design-system/ui/*`), `eslint.config.js` (the `ignores` entry and the `no-restricted-imports` blocks about `@/design-system/ui` and about the design system's imports) and `.prettierrc` (`tailwindStylesheet`, `tailwindFunctions` and the plugin).
    - The Tailwind Vite plugin: the blocks in `vite.config.ts` (in Astro the `vite.plugins` of `astro.config.mjs`); in LSR the `tailwind.css` blocks of `templates/@layout.latte` and of the `entry` list of `vite.config.ts`, and the `@tailwindcss/oxide` and shadcn-vue advisory entries of `pnpm-workspace.yaml`.
    - Utility classes in templates (`class="flex gap-4 ..."`), `@apply` and `@theme`: replace them with the components, the layout classes (`app-stack`, `app-cluster`, `app-grid`, `app-sidebar`, `app-center`), the utilities and tokens. A page or layout avoids `<style>` and one-off CSS;
      a rule the classes cannot express becomes a variant or slot of a component, a layout class, a utility or an own component.
3. **Rewrite the CSS entry** (the table above has its path) to the layers, then the project's tokens (the foundation files come with step 8). Nothing else is imported there except what the design needs (fonts):

    ```css
    @import './design-system/layers.css';
    @import './tokens.css';
    ```

    In **LSR** the entry changes its name from `assets/css/tailwind.css` to `assets/css/app.css`: rename it and point `templates/@layout.latte` (`{asset 'assets/css/app.css'}`), the `entry` list of `vite.config.ts` and `.storybook/preview.ts` at it.

4. **Rewrite the design-system entry** so it re-exports each component from its own file and the project's own components: `export { default as AppDialog } from './ui/AppDialog/AppDialog.vue';` for each component the project uses (the type: `export type { AppMenuItem } from './ui/AppMenu/types';`),
   then `export { default as X } from './ui/X/X.vue';` for each own component (Astro: `src/components/ui/index.ts` re-exports the Astro components, Vue islands take the Vue components from `src/components/ui/vue.ts`). Step 8 puts the components in place; the project's old `design-system/ui/` of generated shadcn primitives is gone by then (step 2), so the folder is free.
5. **ESLint.** Leave the project's rules to step 8: `addon:apply` inserts them through the slots `eslint-imports` and `eslint-configs` (a project made before the slots exists adds the slot lines first; the changelog entry of the template names them). From then on `pnpm run eslint` enforces
   `design-system/no-engine-imports` (no `reka-ui`, floating-ui or polyfill package outside the design-system folder), `design-system/no-deep-imports` (a page imports the entry point only), `design-system/no-inline-style` (no `style` attribute; inside `design-system/` and `components/ui/` a static one may set custom properties only, for a per-instance value: `style="--marquee-duration: 225s"`, never a real property), `design-system/no-style-block` (an error inside `design-system/` and `components/ui/`, a warning outside them) and `design-system/no-style-binding` (outside them only).
   They are the addon's own rules, not `no-restricted-imports`, so the old `no-restricted-imports` blocks of the Tailwind setup (removed in step 2) have nothing to merge into; a block the project wrote for another purpose stays as it is.
6. **Rewrite the pages, layouts and components** on the design system: the sample files of the addon's layers (`layers/addons/design-system/*` of `eSoul-cz/app-templates`) are the starting point; carry your own changes over. Pages import UI from `@/design-system` only.
7. **Tokens and components from the design.** Read the Pencil design (through the Pencil MCP), then rewrite `tokens.css` and record the tokens in `tokens.md` and the components in `components.md` (Status `template`, `edited` or `own`). The `esoul-design-system` skill does both. A person reviews it.
8. **The record.** In `.esoul/template.json` remove the entry `tailwind-shadcn` from `addons`, in `esoul-guidelines.json` replace `package/tailwind-shadcn` with `package/design-system`, then run `bin/templates addon:apply design-system <project>` from an `app-templates` checkout
   (it copies the components, the foundation CSS, the polyfill loader and the lint into the project, adds the dependencies, Storybook, stylelint, the token file and what else is missing, and records the addon). The project no longer needs the `shadcn-vue` skill; remove it from `skills-lock.json` and the agent skill directories.
9. **Check.** `pnpm run stylelint`, `pnpm run eslint`, `pnpm run format:check`, the type check (`tsc`, or `check` in Astro), `pnpm test`, `pnpm run build`, and `pnpm run storybook` to see every component with the project's tokens; `pnpm run storybook:build` and `pnpm run test:a11y` check the widgets.

## Fonts in Storybook

The fonts of an Astro site are `src/config/fonts.mjs`: plain data (name, `cssVariable`, fallbacks, the faces of each family with their files in `src/assets/fonts/`). `astro.config.mjs` gives the list to Astro's Fonts API with `fontProviders.local()`, and `.storybook/preview.ts` turns the same list into the same `@font-face` rules and custom properties (the files are bundled by Vite), because the framework's own font injection cannot read a local provider. Add a family or a face in `fonts.mjs` only; both pick it up. A font from another provider (Google, Fontsource) is read by the framework from `astro.config.mjs` and needs nothing in `preview.ts`.

## Scripts

| Script                     | What it does                                                                                                                                                                                                                                                                       |
| -------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `pnpm run stylelint`       | the project's stylelint preset (`lint/stylelint-preset.mjs`) over the CSS, `<style>` blocks of `.vue` (and `.astro`) files: strict values, no hex, no `!important`, no unknown custom properties, the scope of a component's CSS (`design-system/component-scope`); the CI runs it |
| `pnpm run storybook`       | the catalogue at <http://localhost:6006>: the stories of the components and of the project's own components, with the project's tokens                                                                                                                                             |
| `pnpm run storybook:build` | the static catalogue in `storybook-static/` (ignored by Git, Prettier, ESLint and the type check); the CI builds it                                                                                                                                                                |
| `pnpm run test:a11y`       | the keyboard and axe tests (`*.a11y.spec.ts`) against that build, in Chromium, Firefox and WebKit; local only, never in CI                                                                                                                                                         |

## Review material

- Screenshots for the review against the design, at 390 and 1440 px: `assets/design-review/<YYYY-MM-DD>/` (`assets/` is Git LFS).
- Exports of the Pencil design: `docs/design_pencil/exports/`.
- A visual deviation from the design is written to `tokens.md` or `components.md` ("Deviations") with the client's approval; a one-line code deviation is a lint disable with a description.
