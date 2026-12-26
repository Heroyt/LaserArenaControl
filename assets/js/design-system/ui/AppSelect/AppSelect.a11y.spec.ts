import { expect, test } from '@playwright/test';

import { openStory } from '../a11y-harness';

test('AppSelect › choices keep their order around a group', async ({ page }) => {
    await openStory(page, 'lac-základ-appselect--poradi-skupin');
    await expect(page.locator('select option')).toHaveText(['Intro', 'Rock 1', 'Rock 2', 'Outro']);
});
