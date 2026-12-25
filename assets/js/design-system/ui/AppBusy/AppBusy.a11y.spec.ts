import { expect, test } from '@playwright/test';

import { expectNoAxeViolations, openStory } from '../a11y-harness';

test('AppBusy › the overlay blocks the page, Esc leaves it, and the focus returns when it ends', async ({ page }) => {
    await openStory(page, 'lac-základ-appbusy--stavy');
    const button = page.getByRole('button', { name: 'Nahrát (povede se)' });
    await button.focus();
    await page.keyboard.press('Enter');
    const overlay = page.getByRole('dialog', { name: 'Načítání' });
    await expect(overlay).toBeVisible();
    await expectNoAxeViolations(page, 'busy overlay');
    await page.keyboard.press('Escape');
    await page.keyboard.press('Escape');
    await expect(overlay).toBeVisible();
    await expect(overlay.getByRole('status')).toHaveText('Hotovo');
    await expect(overlay).toBeHidden();
    await expect(button).toBeFocused();
});
