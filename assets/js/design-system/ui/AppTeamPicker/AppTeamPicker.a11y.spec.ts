import { expect, test } from '@playwright/test';

import { openStory } from '../a11y-harness';

// A finger cannot hover: the first tap on a collapsed picker must open it and keep the chosen team.
test.use({ viewport: { width: 810, height: 1080 }, hasTouch: true, isMobile: true });

test('AppTeamPicker › a tap opens the collapsed picker without clearing the team, the next one chooses', async ({ page }) => {
    await openStory(page, 'lac-hra-appteampicker--stavy');
    const picker = page.locator('.app-team-picker[data-collapsed]').first();
    const radios = picker.getByRole('radio');
    await expect(radios.nth(2)).toBeChecked();

    await picker.tap();
    await expect(picker).toHaveAttribute('data-open', 'true');
    await expect(radios.nth(2)).toBeChecked();

    // A second tap at once is ignored (a double tap); this one is a choice.
    await page.waitForTimeout(400);
    await picker.locator('label').nth(4).tap();
    await expect(radios.nth(4)).toBeChecked();
    await expect(picker).not.toHaveAttribute('data-open');
});
