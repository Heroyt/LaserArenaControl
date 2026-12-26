import { expect, test } from '@playwright/test';

import { openStory } from '../a11y-harness';

test('AppLastGames › two to four players and teams take their own Czech form', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-applastgames--sklonovani');
    await expect(page.locator('select option').nth(1)).toContainText(/4 hráči.*3 týmy/);
});
