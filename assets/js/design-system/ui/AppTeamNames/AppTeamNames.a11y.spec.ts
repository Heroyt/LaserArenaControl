import { expect, test } from '@playwright/test';

import { openStory } from '../a11y-harness';

test('AppTeamNames › an emptied name says why', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-appteamnames--stavy');
    const name = page.locator('[data-theme="light"]').getByRole('textbox', { name: 'Název týmu 1' }).first();
    await name.fill('');
    await expect(name).toHaveAttribute('aria-invalid', 'true');
    await expect(name).toHaveAccessibleDescription(/Vyplňte název týmu/);
});
