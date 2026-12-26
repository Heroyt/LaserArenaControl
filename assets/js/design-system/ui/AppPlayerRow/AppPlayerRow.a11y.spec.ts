import { expect, test } from '@playwright/test';

import { openStory } from '../a11y-harness';

test('AppPlayerRow › in the story the arrows raise a player through all the levels the row allows', async ({ page }) => {
    await openStory(page, 'lac-hra-appplayerrow--stavy');
    const rows = page.locator('.app-player-row');
    await expect(rows.first()).toBeVisible();
    const index = await rows.evaluateAll((all) => all.findIndex((row) => row.querySelector('input')?.value === 'Úroveň 3'));
    await rows.nth(index).getByRole('combobox').press('ArrowUp');
    await expect(rows.nth(index).locator('.app-player-row__skill')).toHaveAttribute('data-skill', '4');
});
