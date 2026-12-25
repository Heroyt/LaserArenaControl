import { readFileSync } from 'node:fs';

import { expect, test } from '@playwright/test';
import { expectNoAxeViolations, openStory } from './a11y-harness';

// Every story state of the catalogue (the template's and the project's) (closed, open, disabled, loading, every variant) gets an axe scan, in light and dark.
// One test per story, read from the index of the built Storybook: a failure names the story, and the catalogue is spread over the workers instead of
// being one long test that outgrows any timeout as the catalogue grows.
const index = JSON.parse(readFileSync('storybook-static/index.json', 'utf8')) as {
    entries: Record<string, { id: string; type: string }>;
};
const ids = Object.values(index.entries)
    .filter((entry) => entry.type === 'story')
    .map((entry) => entry.id);

test('the catalogue has stories', () => {
    expect(ids.length).toBeGreaterThan(20);
});

for (const id of ids) {
    test(`${id} passes axe in light and dark`, async ({ page }) => {
        for (const scheme of ['light', 'dark'] as const) {
            await page.emulateMedia({ colorScheme: scheme });
            await openStory(page, id);
            await expectNoAxeViolations(page, `${id} (${scheme})`);
        }
    });
}
