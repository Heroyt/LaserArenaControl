import plugin from './eslint-plugin.mjs';

// The design-system folder of a project (Laravel and LSR `design-system/`, Astro `components/ui/`): its components may set custom properties in a style
// attribute and may use the engine they are built on, but have no <style> block (their CSS is <Name>.css next to them).
const DESIGN_SYSTEM = ['**/design-system/**', '**/components/ui/**'];

/**
 * The ESLint rules of the design system (flat config); the project owns this file. They replace no core rule, so a project's own
 * `no-restricted-imports` block stays the project's.
 * @type {import('eslint').Linter.Config[]}
 */
export default [
    {
        name: 'design-system/outside',
        files: ['**/*.{js,mjs,cjs,ts,mts,cts,vue,astro}'],
        ignores: DESIGN_SYSTEM,
        plugins: { 'design-system': plugin },
        rules: {
            // No reka-ui, floating-ui or polyfill package, and no file of a component: the entry point only.
            'design-system/no-engine-imports': 'error',
            'design-system/no-deep-imports': 'error',
        },
    },
    {
        name: 'design-system/templates',
        files: ['**/*.{vue,astro}'],
        ignores: DESIGN_SYSTEM,
        plugins: { 'design-system': plugin },
        rules: {
            'design-system/no-inline-style': 'error',
        },
    },
    {
        // Inside the design system a style attribute may set custom properties only: the per-instance value of a component (`style="--marquee-duration: 225s"`).
        name: 'design-system/templates-inside',
        files: DESIGN_SYSTEM.map((glob) => `${glob}/*.{vue,astro}`),
        plugins: { 'design-system': plugin },
        rules: {
            'design-system/no-inline-style': ['error', { allowCustomProperties: true }],
            // A component's CSS is <Name>.css next to it: a <style> block is an error here, a warning outside.
            'design-system/no-style-block': ['error', { inside: true }],
        },
    },
    {
        name: 'design-system/outside-templates',
        files: ['**/*.{vue,astro}'],
        ignores: DESIGN_SYSTEM,
        plugins: { 'design-system': plugin },
        rules: {
            // A rule of its own in a page is discouraged, not forbidden: it belongs in a component, a layout primitive or a utility.
            'design-system/no-style-block': 'warn',
            'design-system/no-style-binding': 'error',
        },
    },
];
