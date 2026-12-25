import { defineConfigWithVueTs, vueTsConfigs } from '@vue/eslint-config-typescript';
import prettier from 'eslint-config-prettier';
import vue from 'eslint-plugin-vue';
// design-system addon (eSoul app-templates)
import designSystem from './assets/js/design-system/lint/eslint-config.mjs';

export default defineConfigWithVueTs(
    vue.configs['flat/essential'],
    vueTsConfigs.recommended,
    {
        ignores: [
            '.agents/',
            '.claude/',
            '.codex/',
            'vendor',
            'node_modules',
            'dist',
            'temp',
            'logs',
            'upload',
            'storybook-static',
            'playwright-report',
            'test-results',
            // The scripts of the Latte pages (esbuild), and their build and tests: linted when they move to Vue.
            '.fig',
            'esbuild.mjs',
            'postcss.config.cjs',
            'tests',
            'assets/js/{activityMonitor,datePickers,EventServer,featureConfig,jscolor,loaders,main,router}.ts',
            'assets/js/{api,components,game,gate,includes,interfaces,sw,tables,tournament}/**',
            'assets/js/pages/*.ts',
            'assets/js/pages/{newGame,public}/**',
            'assets/js/pages/settings/*.ts',
        ],
    },
    {
        rules: {
            'vue/multi-word-component-names': 'off',
        },
    },
    // The design system's rules (rule prefix design-system/): no inline styles, no <style> or :style outside the design system, no engine or component-file imports.
    designSystem,
    prettier,
);
