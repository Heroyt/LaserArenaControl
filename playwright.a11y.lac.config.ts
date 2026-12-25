import { defineConfig } from '@playwright/test';

import base from './playwright.a11y.config';

/* LAC's run of the kit's a11y tests: Chromium only, the arenas' browser. The kit's own config and specs are unchanged. */
export default defineConfig({ ...base, projects: base.projects?.filter((project) => project.name === 'chromium') });
