import { expect, test } from '@playwright/test';

import { openStory } from '../a11y-harness';

test('AppHideResults › a switch, toggled by Space and by its label', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-apphideresults--stavy');
    const light = page.locator('[data-theme="light"]');
    const control = light.getByRole('switch', { name: 'Skrýt výsledky na výsledkové tabuli' }).first();
    await control.focus();
    await page.keyboard.press('Space');
    await expect(control).toBeChecked();
    await light.getByText('Skrýt výsledky na výsledkové tabuli').first().click();
    await expect(control).not.toBeChecked();
});
