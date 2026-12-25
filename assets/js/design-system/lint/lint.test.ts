import { ESLint, type Linter } from 'eslint';
import stylelint from 'stylelint';
import { describe, expect, it } from 'vitest';
import vueParser from 'vue-eslint-parser';

import designSystem from './eslint-config.mjs';
import stylelintPreset from './stylelint-preset.mjs';

const vue: Linter.Config = { files: ['**/*.vue'], languageOptions: { parser: vueParser } };

async function rules(config: Linter.Config[], filePath: string, code: string): Promise<string[]> {
    const eslint = new ESLint({ overrideConfigFile: true, overrideConfig: config });
    const [result] = await eslint.lintText(code, { filePath });
    return (result?.messages ?? []).map((message) => message.ruleId ?? `fatal: ${message.message}`);
}

describe('eslint rules of the design system', () => {
    const lint = (filePath: string, code: string) => rules([vue, ...designSystem], filePath, code);

    it('bans :style in a page and warns about <style>, and in the design system allows :style and bans <style>', async () => {
        const sfc = '<template><div :style="{ color: c }" /></template>\n<style>a { color: red }</style>\n';
        expect(await lint('src/pages/Home.vue', sfc)).toEqual(['design-system/no-style-binding', 'design-system/no-style-block']);
        expect(await lint('src/design-system/ui/AppTeaser/AppTeaser.vue', sfc)).toEqual(['design-system/no-style-block']);
        expect(await lint('src/design-system/ui/AppTeaser/AppTeaser.vue', '<template><div :style="{ color: c }" /></template>\n')).toEqual([]);
    });

    it('reports a <style> block in a component of the design system as an error', async () => {
        const eslint = new ESLint({ overrideConfigFile: true, overrideConfig: [vue, ...designSystem] });
        for (const filePath of ['src/design-system/ui/AppTeaser/AppTeaser.vue', 'src/components/ui/AppTeaser/AppTeaser.vue']) {
            const [result] = await eslint.lintText('<template><p>x</p></template>\n<style scoped>p { color: red }</style>\n', { filePath });
            expect(result?.messages.map((message) => [message.ruleId, message.severity])).toEqual([['design-system/no-style-block', 2]]);
            expect(result?.errorCount).toBe(1);
        }
    });

    it('reports a <style> block outside the design system as a warning, not an error', async () => {
        const eslint = new ESLint({ overrideConfigFile: true, overrideConfig: [vue, ...designSystem] });
        const [result] = await eslint.lintText('<template><p>x</p></template>\n<style>p { color: red }</style>\n', {
            filePath: 'src/pages/Home.vue',
        });
        expect(result?.messages.map((message) => [message.ruleId, message.severity])).toEqual([['design-system/no-style-block', 1]]);
        expect(result?.errorCount).toBe(0);
        expect(result?.warningCount).toBe(1);
    });

    it('bans a style attribute outside the design system, custom properties included', async () => {
        for (const style of ['color: red', '--x: 1', '--x: 1; color: red']) {
            expect(await lint('src/pages/Home.vue', `<template><p style="${style}">x</p></template>\n`)).toEqual(['design-system/no-inline-style']);
        }
    });

    it('lets a component of the design system set custom properties in a style attribute, and nothing else', async () => {
        const inside = 'src/design-system/ui/AppTeaser/AppTeaser.vue';
        for (const style of ['--marquee-duration: 225s', '--x: 1; --y: calc(var(--space-m) * 2);']) {
            expect(await lint(inside, `<template><p style="${style}">x</p></template>\n`)).toEqual([]);
        }
        for (const style of ['color: red', '--x: 1; color: red', 'color: red; --x: 1', '']) {
            expect(await lint(inside, `<template><p style="${style}">x</p></template>\n`)).toEqual(['design-system/no-inline-style']);
        }
    });

    it('bans the engine outside the design system, in scripts and in .vue, and allows it inside', async () => {
        const engine = [
            "import { DropdownMenuRoot } from 'reka-ui';",
            "import { computePosition } from '@floating-ui/dom';",
            "import 'invokers-polyfill';",
            "export * from '@oddbird/popover-polyfill';",
        ].join('\n');
        expect(await lint('src/lib/menu.ts', engine)).toEqual(Array(4).fill('design-system/no-engine-imports'));
        expect(await lint('src/pages/Home.vue', `<script setup>\n${engine}\n</script>\n`)).toEqual(Array(4).fill('design-system/no-engine-imports'));
        expect(await lint('src/design-system/ui/AppMenu/AppMenu.vue', `<script setup>\n${engine}\n</script>\n`)).toEqual([]);
        expect(await lint('src/components/ui/AppMenu/AppMenu.vue', `<script setup>\n${engine}\n</script>\n`)).toEqual([]);
    });

    it('lets a page import the entry point only, not the file of a component', async () => {
        const deep = [
            "import AppButton from '@/design-system/ui/AppButton/AppButton.vue';",
            "import { AppButton as B } from '../design-system/ui/AppButton/AppButton.vue';",
            "import AppCard from '../components/ui/AppCard/AppCard.astro';",
            "import { AppButton as C } from '../components/ui/AppButton/AppButton.vue';",
        ].join('\n');
        expect(await lint('src/pages/Home.vue', `<script setup>\n${deep}\n</script>\n`)).toEqual(Array(4).fill('design-system/no-deep-imports'));

        const entries = [
            "import { AppButton } from '@/design-system';",
            "import { AppButton as A } from '@/design-system/index';",
            "import { loadPolyfills } from '@/design-system/polyfills';",
            "import { AppCard } from '../components/ui';",
            "import { AppButton as B } from '../components/ui/vue';",
            "import { loadPolyfills as load } from '../components/ui/polyfills';",
            "import { x } from '@/components/sign-in/UserMenu.vue';",
        ].join('\n');
        expect(await lint('src/pages/Home.vue', `<script setup>\n${entries}\n</script>\n`)).toEqual([]);
        expect(await lint('src/design-system/ui/AppButton/AppButton.vue', `<script setup>\n${deep}\n</script>\n`)).toEqual([]);
    });

    it('lets a design-system component import the components it is composed of, in any nesting', async () => {
        const sibling = [
            "import AppButton from '../AppButton/AppButton.vue';",
            "import { items } from '../AppMenu/items';",
            "import AppLink from '../AppLink/AppLink.vue';",
            "import AppCard from '../AppCard/AppCard.astro';",
            "import AppCarouselSlide from './AppCarouselSlide.vue';",
            "import AppButtonAlias from '@/design-system/ui/AppButton/AppButton.vue';",
        ].join('\n');
        const code = `<script setup>\n${sibling}\n</script>\n`;
        expect(await lint('src/design-system/ui/AppScratch/AppScratch.vue', code)).toEqual([]);
        expect(await lint('src/design-system/ui/AppScratch/parts/AppScratchItem.vue', code)).toEqual([]);
        expect(await lint('src/components/ui/AppScratch/AppScratch.vue', code)).toEqual([]);
    });

    it('stays in force when the project blocks other imports with its own no-restricted-imports', async () => {
        const project: Linter.Config = {
            files: ['**/*.ts'],
            rules: { 'no-restricted-imports': ['error', { paths: ['lodash'] }] },
        };
        expect(await rules([...designSystem, project], 'src/a.ts', "import 'reka-ui';\nimport 'lodash';")).toEqual([
            'design-system/no-engine-imports',
            'no-restricted-imports',
        ]);
    });
});

describe('stylelint preset of the design system', () => {
    const tokens = ':root { --text: 1; --surface: 2; --accent: 3; }\n';
    const lint = async (code: string, codeFilename = 'src/components/a.css') => {
        const result = await stylelint.lint({ code: tokens + code, codeFilename, config: { extends: [], ...stylelintPreset } });
        return result.results[0]?.warnings.map((warning) => warning.rule) ?? [];
    };

    it('rejects hex, colour literals, px, !important, ids and unknown custom properties', async () => {
        expect(await lint('a { color: #fff; }')).toContain('color-no-hex');
        expect(await lint('a { border: thin solid rgb(0 0 0); }')).toContain('declaration-property-value-disallowed-list');
        expect(await lint('a { inline-size: 10px; }')).toContain('declaration-property-unit-disallowed-list');
        expect(await lint('a { color: var(--text) !important; }')).toContain('declaration-no-important');
        expect(await lint('#a { color: var(--text); }')).toContain('selector-max-id');
        expect(await lint('a { color: var(--made-up); }')).toContain('no-unknown-custom-properties');
    });

    it('rejects a :has() anchored at the root, and accepts one anchored at a component', async () => {
        for (const selector of [
            'html:has(dialog:modal)',
            'body:has([data-menu]:not([hidden])) .banner',
            ':root:has(dialog[open])',
            'html[data-theme="dark"]:has(.a)',
            '.page > body:has(.a), .b',
            ':global(body:has(.a)) .banner',
        ]) {
            expect(await lint(`${selector} { color: var(--text); }`), selector).toContain('selector-disallowed-list');
        }
        for (const selector of [
            '.card:has(:focus-visible) .arrow',
            'html[data-scroll-lock]',
            '.body:has(.a)',
            'main:has(h1)',
            '.app-field:has(:disabled) .label',
        ]) {
            expect(await lint(`${selector} { color: var(--text); }`), selector).toEqual([]);
        }
    });

    it('rejects a colour literal next to a token in the same value', async () => {
        expect(await lint('a { box-shadow: 0 0 0 0.1rem var(--accent), 0 0 0 0.2rem rgb(0 0 0); }')).toContain(
            'declaration-property-value-disallowed-list',
        );
        expect(await lint('a { border: thin solid oklch(0.5 0.1 200); outline-color: var(--accent); }')).toContain(
            'declaration-property-value-disallowed-list',
        );
        expect(await lint('a { border: thin solid rgb(0 0 0 / calc(1 / 2)); }')).toContain('declaration-property-value-disallowed-list');
        expect(await lint('a { outline: thin solid oklch(0.5 0.1 calc(200 + 10)); }')).toContain('declaration-property-value-disallowed-list');
    });

    it('accepts tokens and colours computed from tokens', async () => {
        expect(await lint('a { color: var(--text); background: color-mix(in oklab, var(--accent) 80%, var(--surface)); padding: 0.5rem; }')).toEqual(
            [],
        );
        expect(await lint('a { outline: thin solid rgb(from var(--accent) r g b / calc(alpha / 2)); }')).toEqual([]);
        expect(await lint('a { outline: thin solid rgb(from var( --accent) r g b / 0.5); }')).toEqual([]);
    });

    it('requires a description on a disable', async () => {
        expect(await lint('/* stylelint-disable-next-line color-no-hex */\na { color: #fff; }')).toContain('--report-descriptionless-disables');
        expect(
            await lint(
                '/* stylelint-disable-next-line color-no-hex, scale-unlimited/declaration-strict-value -- the brand needs it */\na { color: #fff; }',
            ),
        ).toEqual([]);
    });

    it('allows literals in tokens.css', async () => {
        expect(await lint('@layer tokens { :root { --brand: #0a5; --size: 10px; } }', 'src/styles/tokens.css')).toEqual([]);
    });
});

describe('stylelint rule design-system/component-scope', () => {
    const lint = async (code: string, codeFilename = 'src/components/ui/AppCard/AppCard.css') => {
        const result = await stylelint.lint({ code, codeFilename, config: { extends: [], ...stylelintPreset } });
        return result.results[0]?.warnings.filter((warning) => warning.rule === 'design-system/component-scope') ?? [];
    };

    it('accepts a selector rooted at the component class, its parts and its states, in a list and in a nested at-rule', async () => {
        const css = `@layer components {
            .app-card { margin: 0; }
            .app-card[data-variant='raised'] { margin: 0; }
            .app-card:is(:hover, :focus-visible), .app-card__title { margin: 0; }
            .app-card > .app-card__body + p { margin: 0; }
            @media (min-width: 48rem) { .app-card--wide { margin: 0; } }
            .app-card { & .inner { margin: 0; } &:hover { margin: 0; } }
        }`;
        expect(await lint(css)).toEqual([]);
    });

    it('flags a selector without the component class, and names it', async () => {
        for (const selector of ['p', '.card', '.app-card-grid', '.other .app-link', ':not(.app-card)', ':is(.app-card)', '.app-card, .app-link']) {
            const warnings = await lint(`@layer components { ${selector} { margin: 0; } }`);
            expect(warnings.length, selector).toBe(1);
            expect(warnings[0]?.text, selector).toContain('.app-card');
        }
    });

    it('flags :global() even beside the component class', async () => {
        const warnings = await lint('.app-card :global(.x) { margin: 0; }');
        expect(warnings.map((warning) => warning.text)).toEqual([expect.stringContaining(':global()')]);
    });

    it('ignores keyframes, font-face and property, and wants the keyframes named after the component', async () => {
        const css = `@keyframes app-card-in { from { opacity: 0; } 50% { opacity: 0.5; } to { opacity: 1; } }
        @font-face { font-family: 'Inter'; src: local('Inter'); }
        @property --app-card-angle { syntax: '<angle>'; inherits: false; initial-value: 0deg; }
        .app-card { animation: app-card-in 1s; }`;
        expect(await lint(css)).toEqual([]);
        const warnings = await lint('@keyframes fade { from { opacity: 0; } to { opacity: 1; } }');
        expect(warnings.map((warning) => warning.text)).toEqual([expect.stringContaining('"fade"')]);
    });

    it('takes the class from the file name, and leaves other files alone', async () => {
        expect(await lint('.app-text-field { margin: 0; }', 'src/components/ui/AppTextField/AppTextField.css')).toEqual([]);
        expect(await lint('.app-textfield { margin: 0; }', 'src/components/ui/AppTextField/AppTextField.css')).toHaveLength(1);
        expect(await lint('p { margin: 0; }', 'resources/js/design-system/ui/AppCard/AppCard.css')).toHaveLength(1);
        expect(await lint('p { margin: 0; }', 'src/styles/base.css')).toEqual([]);
        expect(await lint('p { margin: 0; }', 'src/components/ui/AppCard/layout.css')).toEqual([]);
    });
});
