import { defineConfig } from '@playwright/test';

import base from './playwright.a11y.config';

/*
 * LAC's run of the kit's a11y tests: Chromium and WebKit, the arenas' Chrome and iPads (docs/adr/0009). It serves the built
 * Storybook on a port of its own and never takes over a running server, which could be another checkout's. The kit's config is unchanged.
 */
export default defineConfig({
    ...base,
    use: { ...base.use, baseURL: 'http://localhost:6117' },
    webServer: {
        command: 'vite preview --config .storybook/vite.config.ts --outDir storybook-static --port 6117 --strictPort',
        url: 'http://localhost:6117/iframe.html',
        reuseExistingServer: false,
    },
    projects: base.projects?.filter((project) => project.name !== 'firefox'),
});
