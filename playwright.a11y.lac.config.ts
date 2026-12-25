import { defineConfig } from '@playwright/test';

import base from './playwright.a11y.config';

/* LAC's run of the kit's a11y tests: Chromium and WebKit, the arenas' Chrome and iPads (docs/adr/0009). The kit's own config is unchanged. */
export default defineConfig({ ...base, projects: base.projects?.filter((project) => project.name !== 'firefox') });
